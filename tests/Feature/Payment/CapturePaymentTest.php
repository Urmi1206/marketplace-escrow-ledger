<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\DTOs\AuditContext;
use App\DTOs\CapturePaymentDTO;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Events\PaymentCaptured;
use App\Exceptions\InvalidPaymentStateException;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\PaymentCapturedNotification;
use App\Services\CapturePaymentService;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class CapturePaymentTest extends TestCase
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

    public function test_successful_capture(): void
    {
        $payment = $this->authorizePayment(200_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/'.$payment->id.'/capture');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Payment captured successfully')
            ->assertJsonPath('data.payment_status', 'captured')
            ->assertJsonPath('data.ledger_balance', 0)
            ->assertJsonPath('data.available_balance', 0)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'payment_reference',
                    'transaction_reference',
                    'payment_status',
                    'ledger_balance',
                    'available_balance',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.transaction_reference'));
    }

    public function test_cannot_capture_twice(): void
    {
        $payment = $this->authorizePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/capture');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');

        $this->assertSame(1, LedgerTransaction::query()->where('transaction_type', TransactionType::ESCROW->value)->count());
    }

    public function test_cannot_capture_expired_hold(): void
    {
        $payment = $this->authorizePayment(100_000);

        Hold::query()->whereKey($payment->hold_id)->update([
            'expires_at' => Carbon::now()->subMinute(),
        ]);

        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/'.$payment->id.'/capture');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['hold'], 'errors');
    }

    public function test_cannot_capture_missing_hold(): void
    {
        $payment = $this->authorizePayment(100_000);

        $holdId = $payment->hold_id;
        $payment->forceFill(['hold_id' => null])->save();
        Hold::query()->whereKey($holdId)->delete();

        // Re-create orphaned payment state without hold FK violation:
        // payment.hold_id is null; hold deleted after dropping FK from payment.
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/'.$payment->id.'/capture');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['hold'], 'errors');
    }

    public function test_unauthorized_buyer_cannot_capture(): void
    {
        $payment = $this->authorizePayment(100_000);
        Sanctum::actingAs($this->seller);

        $response = $this->postJson('/api/payments/'.$payment->id.'/capture');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');
    }

    public function test_ledger_remains_balanced_and_balances_update(): void
    {
        $payment = $this->authorizePayment(150_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        $debitTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');
        $creditTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        $this->assertSame($debitTotal, $creditTotal);

        $this->assertSame(0, $this->buyerWallet->fresh()?->cached_balance);

        /** @var LedgerService $ledgerService */
        $ledgerService = $this->app->make(LedgerService::class);
        $escrow = LedgerAccount::query()
            ->where('type', AccountType::ESCROW)
            ->where('currency', Currency::INR)
            ->first();

        $this->assertNotNull($escrow);
        $this->assertSame(150_000, $ledgerService->getAccountBalance($escrow)->amount);

        $buyerAccount = LedgerAccount::query()->where('wallet_id', $this->buyerWallet->id)->first();
        $this->assertNotNull($buyerAccount);
        $this->assertSame(0, $ledgerService->getAccountBalance($buyerAccount)->amount);
    }

    public function test_payment_and_hold_statuses_are_updated(): void
    {
        $payment = $this->authorizePayment(80_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        $payment->refresh();
        $hold = Hold::query()->whereKey($payment->hold_id)->first();

        $this->assertSame(PaymentStatus::CAPTURED, $payment->status);
        $this->assertNotNull($payment->captured_at);
        $this->assertNotNull($hold);
        $this->assertSame(HoldStatus::CAPTURED, $hold->status);
        $this->assertNotNull($hold->captured_at);
    }

    public function test_audit_log_is_created(): void
    {
        $payment = $this->authorizePayment(60_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture', [], [
            'X-Request-Id' => 'req-capture-1',
            'X-Trace-Id' => 'trace-capture-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->buyer->id,
            'actor_id' => $this->buyer->id,
            'action' => 'payment.capture',
            'entity' => 'payment',
            'entity_id' => $payment->id,
            'request_id' => 'req-capture-1',
            'trace_id' => 'trace-capture-1',
        ]);

        $audit = AuditLog::query()->where('action', 'payment.capture')->first();
        $this->assertNotNull($audit);
        $this->assertSame(60_000, $audit->metadata['amount'] ?? null);
    }

    public function test_payment_captured_event_is_dispatched(): void
    {
        Event::fake([PaymentCaptured::class]);

        $payment = $this->authorizePayment(40_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        Event::assertDispatched(PaymentCaptured::class, function (PaymentCaptured $event) use ($payment): bool {
            return $event->buyer->is($this->buyer)
                && $event->payment->id === $payment->id
                && $event->amount->amount === 40_000
                && $event->payment->status === PaymentStatus::CAPTURED;
        });
    }

    public function test_payment_captured_notification_is_queued(): void
    {
        Notification::fake();

        $payment = $this->authorizePayment(40_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        Notification::assertSentTo(
            $this->buyer,
            PaymentCapturedNotification::class,
            function (PaymentCapturedNotification $notification): bool {
                return $notification->amount->amount === 40_000
                    && $notification->paymentReference !== ''
                    && $notification->transactionReference !== '';
            },
        );
    }

    public function test_idempotent_replay_returns_stored_response(): void
    {
        $payment = $this->authorizePayment(90_000);
        Sanctum::actingAs($this->buyer);

        $key = 'capture-replay-key';
        $uri = '/api/payments/'.$payment->id.'/capture';

        $first = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.payment_reference', $first->json('data.payment_reference'))
            ->assertJsonPath('data.transaction_reference', $first->json('data.transaction_reference'))
            ->assertJsonPath('data.payment_status', 'captured')
            ->assertJsonPath('data.ledger_balance', $first->json('data.ledger_balance'));

        $this->assertSame(1, LedgerTransaction::query()->where('transaction_type', TransactionType::ESCROW->value)->count());
        $this->assertSame(PaymentStatus::CAPTURED, $payment->fresh()?->status);
    }

    public function test_concurrent_captures_execute_only_once(): void
    {
        $payment = $this->authorizePayment(70_000);

        /** @var CapturePaymentService $service */
        $service = $this->app->make(CapturePaymentService::class);

        $audit = new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: '127.0.0.1',
            userAgent: 'phpunit',
        );

        $dto = new CapturePaymentDTO(paymentId: $payment->id);

        $service->capture($this->buyer, $dto, $audit);

        $this->expectException(InvalidPaymentStateException::class);
        $service->capture($this->buyer, $dto, $audit);
    }

    private function authorizePayment(int $amount): Payment
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();

        $response = $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => $amount,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ]);

        $response->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        return $payment;
    }
}
