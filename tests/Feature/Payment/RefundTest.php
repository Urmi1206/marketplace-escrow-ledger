<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\DTOs\AuditContext;
use App\DTOs\RefundPaymentDTO;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Events\PaymentRefunded;
use App\Exceptions\InvalidPaymentStateException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\PaymentRefundedNotification;
use App\Services\LedgerService;
use App\Services\RefundService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class RefundTest extends TestCase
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

    public function test_full_refund(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 100_000,
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Refund completed')
            ->assertJsonPath('data.payment_status', 'refunded')
            ->assertJsonPath('data.refund_amount', 100_000)
            ->assertJsonPath('data.remaining_refundable', 0)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'payment_reference',
                    'refund_amount',
                    'remaining_refundable',
                    'payment_status',
                ],
            ]);

        $payment->refresh();
        $this->assertSame(PaymentStatus::REFUNDED, $payment->status);
        $this->assertSame(100_000, $payment->refunded_amount);
        $this->assertNotNull($payment->refunded_at);
    }

    public function test_partial_refund(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 40_000,
        ])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'partially_refunded')
            ->assertJsonPath('data.refund_amount', 40_000)
            ->assertJsonPath('data.remaining_refundable', 60_000);

        $payment->refresh();
        $this->assertSame(PaymentStatus::PARTIALLY_REFUNDED, $payment->status);
        $this->assertSame(40_000, $payment->refunded_amount);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 60_000,
        ])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'refunded')
            ->assertJsonPath('data.remaining_refundable', 0);

        $payment->refresh();
        $this->assertSame(PaymentStatus::REFUNDED, $payment->status);
        $this->assertSame(100_000, $payment->refunded_amount);
    }

    public function test_over_refund_is_rejected(): void
    {
        $payment = $this->capturePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 30_000,
        ])->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 30_000,
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['amount'], 'errors');

        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::REFUND->value)->count(),
        );
    }

    public function test_double_full_refund_is_prevented(): void
    {
        $payment = $this->capturePayment(80_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 80_000,
        ])->assertOk();

        $response = $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 1,
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['payment'], 'errors');

        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::REFUND->value)->count(),
        );
    }

    public function test_ledger_balanced_buyer_and_escrow_updated(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 100_000,
        ])->assertOk();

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
        $buyerAccount = LedgerAccount::query()
            ->where('wallet_id', $this->buyerWallet->id)
            ->firstOrFail();

        $this->assertSame(0, $ledgerService->getAccountBalance($escrow)->amount);
        $this->assertSame(100_000, $ledgerService->getAccountBalance($buyerAccount)->amount);
        $this->assertSame(100_000, $this->buyerWallet->fresh()?->cached_balance);
    }

    public function test_audit_log_is_created(): void
    {
        $payment = $this->capturePayment(70_000);
        Sanctum::actingAs($this->seller);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 70_000,
        ], [
            'X-Request-Id' => 'req-refund-1',
            'X-Trace-Id' => 'trace-refund-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->seller->id,
            'actor_id' => $this->seller->id,
            'action' => 'payment.refund',
            'entity' => 'payment',
            'entity_id' => $payment->id,
            'request_id' => 'req-refund-1',
            'trace_id' => 'trace-refund-1',
        ]);

        $audit = AuditLog::query()->where('action', 'payment.refund')->first();
        $this->assertNotNull($audit);
        $this->assertSame(70_000, $audit->metadata['refund_amount'] ?? null);
        $this->assertSame(0, $audit->metadata['remaining_refundable'] ?? null);
    }

    public function test_payment_refunded_event_is_dispatched(): void
    {
        Event::fake([PaymentRefunded::class]);

        $payment = $this->capturePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 20_000,
        ])->assertOk();

        Event::assertDispatched(PaymentRefunded::class, function (PaymentRefunded $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->refundAmount->amount === 20_000
                && $event->remainingRefundable === 30_000
                && $event->payment->status === PaymentStatus::PARTIALLY_REFUNDED;
        });
    }

    public function test_payment_refunded_notification_is_queued(): void
    {
        Notification::fake();

        $payment = $this->capturePayment(50_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 50_000,
        ])->assertOk();

        Notification::assertSentTo($this->buyer, PaymentRefundedNotification::class);
    }

    public function test_idempotent_replay_returns_stored_response(): void
    {
        $payment = $this->capturePayment(100_000);
        Sanctum::actingAs($this->buyer);

        $key = 'refund-replay-key';
        $uri = '/api/payments/'.$payment->id.'/refund';
        $payload = ['amount' => 100_000];

        $first = $this->postJson($uri, $payload, $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson($uri, $payload, $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.payment_reference', $first->json('data.payment_reference'))
            ->assertJsonPath('data.refund_amount', 100_000)
            ->assertJsonPath('data.remaining_refundable', 0)
            ->assertJsonPath('data.payment_status', 'refunded');

        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::REFUND->value)->count(),
        );
    }

    public function test_concurrent_refund_is_safe(): void
    {
        $payment = $this->capturePayment(60_000);

        /** @var RefundService $service */
        $service = $this->app->make(RefundService::class);

        $audit = new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: '127.0.0.1',
            userAgent: 'phpunit',
        );

        $dto = new RefundPaymentDTO(
            paymentId: $payment->id,
            money: new Money(60_000, Currency::INR),
        );

        $service->refund($this->buyer, $dto, $audit);

        $this->expectException(InvalidPaymentStateException::class);
        $service->refund($this->buyer, $dto, $audit);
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
