<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\DTOs\AuditContext;
use App\DTOs\ReleaseEscrowDTO;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Events\EscrowReleased;
use App\Exceptions\InvalidPaymentStateException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\EscrowReleasedNotification;
use App\Services\LedgerService;
use App\Services\ReleaseEscrowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class ReleaseEscrowTest extends TestCase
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

        config(['payments.platform_fee_percent' => 5]);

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

    public function test_successful_release(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/'.$payment->id.'/release');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Escrow released successfully')
            ->assertJsonPath('data.payment_status', 'released')
            ->assertJsonPath('data.seller_amount', 95_000)
            ->assertJsonPath('data.platform_fee', 5_000)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'payment_reference',
                    'seller_amount',
                    'platform_fee',
                    'transaction_reference',
                    'payment_status',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.transaction_reference'));
    }

    public function test_cannot_release_twice(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/release')->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/release');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');

        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::RELEASE->value)->count(),
        );
    }

    public function test_invalid_payment_state_is_rejected(): void
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 50_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 50_000,
            'currency' => 'INR',
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        $response = $this->postJson('/api/payments/'.$payment->id.'/release');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');
    }

    public function test_ledger_balanced_and_fee_split_correctly(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/release')->assertOk();

        $debitTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');
        $creditTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        $this->assertSame($debitTotal, $creditTotal);

        /** @var LedgerService $ledgerService */
        $ledgerService = $this->app->make(LedgerService::class);

        $escrow = LedgerAccount::query()
            ->where('type', AccountType::ESCROW)
            ->where('currency', Currency::INR)
            ->firstOrFail();
        $platformFee = LedgerAccount::query()
            ->where('type', AccountType::PLATFORM_FEE)
            ->where('currency', Currency::INR)
            ->firstOrFail();
        $sellerAccount = LedgerAccount::query()
            ->where('wallet_id', $this->sellerWallet->id)
            ->firstOrFail();

        $this->assertSame(0, $ledgerService->getAccountBalance($escrow)->amount);
        $this->assertSame(5_000, $ledgerService->getAccountBalance($platformFee)->amount);
        $this->assertSame(95_000, $ledgerService->getAccountBalance($sellerAccount)->amount);
        $this->assertSame(95_000, $this->sellerWallet->fresh()?->cached_balance);

        $payment->refresh();
        $this->assertSame(PaymentStatus::RELEASED, $payment->status);
        $this->assertSame(5_000, $payment->fee);
        $this->assertSame(95_000, $payment->net_amount);
        $this->assertNotNull($payment->released_at);
    }

    public function test_audit_log_is_created(): void
    {
        $payment = $this->capturePayment(80_000);
        Sanctum::actingAs($this->seller);

        $this->postJson('/api/payments/'.$payment->id.'/release', [], [
            'X-Request-Id' => 'req-release-1',
            'X-Trace-Id' => 'trace-release-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->seller->id,
            'actor_id' => $this->seller->id,
            'action' => 'payment.release',
            'entity' => 'payment',
            'entity_id' => $payment->id,
            'request_id' => 'req-release-1',
            'trace_id' => 'trace-release-1',
        ]);

        $audit = AuditLog::query()->where('action', 'payment.release')->first();
        $this->assertNotNull($audit);
        $this->assertSame(4_000, $audit->metadata['platform_fee'] ?? null);
        $this->assertSame(76_000, $audit->metadata['seller_amount'] ?? null);
    }

    public function test_escrow_released_event_is_dispatched(): void
    {
        Event::fake([EscrowReleased::class]);

        $payment = $this->capturePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/release')->assertOk();

        Event::assertDispatched(EscrowReleased::class, function (EscrowReleased $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->sellerAmount->amount === 47_500
                && $event->platformFee->amount === 2_500
                && $event->payment->status === PaymentStatus::RELEASED;
        });
    }

    public function test_escrow_released_notification_is_queued(): void
    {
        Notification::fake();

        $payment = $this->capturePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/release')->assertOk();

        Notification::assertSentTo($this->seller, EscrowReleasedNotification::class);
        Notification::assertSentTo($this->buyer, EscrowReleasedNotification::class);
    }

    public function test_idempotent_replay_returns_stored_response(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $key = 'release-replay-key';
        $uri = '/api/payments/'.$payment->id.'/release';

        $first = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.payment_reference', $first->json('data.payment_reference'))
            ->assertJsonPath('data.transaction_reference', $first->json('data.transaction_reference'))
            ->assertJsonPath('data.seller_amount', 95_000)
            ->assertJsonPath('data.platform_fee', 5_000)
            ->assertJsonPath('data.payment_status', 'released');

        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::RELEASE->value)->count(),
        );
    }

    public function test_concurrent_release_executes_only_once(): void
    {
        $payment = $this->capturePayment(60_000);

        /** @var ReleaseEscrowService $service */
        $service = $this->app->make(ReleaseEscrowService::class);

        $audit = new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: '127.0.0.1',
            userAgent: 'phpunit',
        );

        $dto = new ReleaseEscrowDTO(paymentId: $payment->id);

        $service->release($this->buyer, $dto, $audit);

        $this->expectException(InvalidPaymentStateException::class);
        $service->release($this->buyer, $dto, $audit);
    }

    private function capturePayment(int $amount): Payment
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

        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        return $payment->fresh() ?? $payment;
    }
}
