<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\DTOs\AuditContext;
use App\DTOs\VoidAuthorizationDTO;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletStatus;
use App\Events\PaymentVoided;
use App\Exceptions\InvalidPaymentStateException;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\PaymentVoidedNotification;
use App\Services\VoidAuthorizationService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class VoidAuthorizationTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $buyer;

    private User $seller;

    private Wallet $buyerWallet;

    private Wallet $sellerWallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->create();
        $this->seller = User::factory()->create();

        $this->buyerWallet = Wallet::query()->create([
            'user_id' => $this->buyer->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $this->sellerWallet = Wallet::query()->create([
            'user_id' => $this->seller->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        LedgerAccount::query()->create([
            'wallet_id' => $this->buyerWallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);

        LedgerAccount::query()->create([
            'wallet_id' => $this->sellerWallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);
    }

    public function test_successful_void(): void
    {
        $payment = $this->authorizePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/'.$payment->id.'/void');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Authorization voided successfully')
            ->assertJsonPath('data.payment_status', 'voided')
            ->assertJsonPath('data.held_balance', 0)
            ->assertJsonPath('data.available_balance', 100_000)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'payment_reference',
                    'payment_status',
                    'held_balance',
                    'available_balance',
                ],
            ]);

        $payment->refresh();
        $this->assertSame(PaymentStatus::VOIDED, $payment->status);
        $this->assertNotNull($payment->voided_at);

        $hold = Hold::query()->whereKey($payment->hold_id)->firstOrFail();
        $this->assertSame(HoldStatus::VOIDED, $hold->status);
        $this->assertNotNull($hold->voided_at);
    }

    public function test_cannot_void_captured_payment(): void
    {
        $payment = $this->authorizePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/void');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');
    }

    public function test_cannot_void_released_payment(): void
    {
        $payment = $this->authorizePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();
        $this->postJson('/api/payments/'.$payment->id.'/release')->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/void');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');
    }

    public function test_cannot_void_refunded_payment(): void
    {
        $payment = $this->authorizePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();
        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 50_000,
        ])->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/void');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');
    }

    public function test_cannot_void_twice(): void
    {
        $payment = $this->authorizePayment(40_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/void')->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/void');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');

        $this->assertSame(
            1,
            Hold::query()->where('status', HoldStatus::VOIDED->value)->count(),
        );
    }

    public function test_held_amount_released_and_available_balance_restored(): void
    {
        $payment = $this->authorizePayment(75_000);

        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);

        $this->assertSame(75_000, $walletService->getHeldBalance($this->buyerWallet)->amount);
        $this->assertSame(0, $walletService->getAvailableBalance($this->buyerWallet)->amount);
        $this->assertSame(75_000, $walletService->getLedgerBalance($this->buyerWallet)->amount);

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/void')->assertOk();

        $this->assertSame(0, $walletService->getHeldBalance($this->buyerWallet)->amount);
        $this->assertSame(75_000, $walletService->getAvailableBalance($this->buyerWallet)->amount);
        $this->assertSame(75_000, $walletService->getLedgerBalance($this->buyerWallet)->amount);
        $this->assertSame(75_000, $this->buyerWallet->fresh()?->cached_balance);
    }

    public function test_ledger_unchanged(): void
    {
        $payment = $this->authorizePayment(60_000);

        $entryCountBefore = LedgerEntry::query()->count();
        $debitBefore = (int) LedgerEntry::query()->sum('amount');

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/void')->assertOk();

        $this->assertSame($entryCountBefore, LedgerEntry::query()->count());
        $this->assertSame($debitBefore, (int) LedgerEntry::query()->sum('amount'));
    }

    public function test_audit_log_is_created(): void
    {
        $payment = $this->authorizePayment(55_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/void', [], [
            'X-Request-Id' => 'req-void-1',
            'X-Trace-Id' => 'trace-void-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->buyer->id,
            'actor_id' => $this->buyer->id,
            'action' => 'payment.void',
            'entity' => 'payment',
            'entity_id' => $payment->id,
            'request_id' => 'req-void-1',
            'trace_id' => 'trace-void-1',
        ]);

        $audit = AuditLog::query()->where('action', 'payment.void')->first();
        $this->assertNotNull($audit);
        $this->assertSame(55_000, $audit->metadata['amount'] ?? null);
        $this->assertSame(0, $audit->metadata['held_balance'] ?? null);
        $this->assertSame(55_000, $audit->metadata['available_balance'] ?? null);
    }

    public function test_payment_voided_event_and_notification_are_dispatched(): void
    {
        Event::fake([PaymentVoided::class]);
        Notification::fake();

        $payment = $this->authorizePayment(45_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/void')->assertOk();

        Event::assertDispatched(PaymentVoided::class, function (PaymentVoided $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->payment->status === PaymentStatus::VOIDED
                && $event->hold->status === HoldStatus::VOIDED
                && $event->amount->amount === 45_000
                && $event->heldBalance->amount === 0
                && $event->availableBalance->amount === 45_000;
        });
    }

    public function test_payment_voided_notification_is_queued(): void
    {
        Notification::fake();

        $payment = $this->authorizePayment(45_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/void')->assertOk();

        Notification::assertSentTo($this->buyer, PaymentVoidedNotification::class);
    }

    public function test_idempotent_replay_returns_stored_response(): void
    {
        $payment = $this->authorizePayment(90_000);
        Sanctum::actingAs($this->buyer);

        $key = 'void-replay-key';
        $uri = '/api/payments/'.$payment->id.'/void';

        $first = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.payment_reference', $first->json('data.payment_reference'))
            ->assertJsonPath('data.payment_status', 'voided')
            ->assertJsonPath('data.held_balance', 0)
            ->assertJsonPath('data.available_balance', 90_000);

        $this->assertSame(
            1,
            Hold::query()->where('status', HoldStatus::VOIDED->value)->count(),
        );
    }

    public function test_concurrent_void_is_safe(): void
    {
        $payment = $this->authorizePayment(70_000);

        /** @var VoidAuthorizationService $service */
        $service = $this->app->make(VoidAuthorizationService::class);

        $audit = new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: '127.0.0.1',
            userAgent: 'phpunit',
        );

        $dto = new VoidAuthorizationDTO(paymentId: $payment->id);

        $service->void($this->buyer, $dto, $audit);

        $this->expectException(InvalidPaymentStateException::class);
        $service->void($this->buyer, $dto, $audit);
    }

    private function authorizePayment(int $amount): Payment
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => $amount,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        return $payment;
    }
}
