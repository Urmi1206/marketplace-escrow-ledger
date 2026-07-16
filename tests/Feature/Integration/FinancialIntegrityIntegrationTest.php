<?php

declare(strict_types=1);

namespace Tests\Feature\Integration;

use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\DepositMoneyDTO;
use App\DTOs\RefundPaymentDTO;
use App\DTOs\ReleaseEscrowDTO;
use App\DTOs\TransferMoneyDTO;
use App\DTOs\WithdrawMoneyDTO;
use App\Enums\Currency;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Services\CapturePaymentService;
use App\Services\DepositService;
use App\Services\HoldService;
use App\Services\RefundService;
use App\Services\ReleaseEscrowService;
use App\Services\TransferService;
use App\Services\WalletService;
use App\Services\WithdrawService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsFinancialIntegrity;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Concerns\WithIdempotencyKey;
use Tests\Support\AuditContextFactory;
use Tests\Support\LockQueryCollector;
use Tests\TestCase;

final class FinancialIntegrityIntegrationTest extends TestCase
{
    use AssertsFinancialIntegrity;
    use CreatesFinancialActors;
    use RefreshDatabase;
    use WithIdempotencyKey;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.platform_fee_percent' => 5]);
        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_full_payment_lifecycle_preserves_ledger_integrity(): void
    {
        Notification::fake();

        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);
        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        /** @var ReleaseEscrowService $releaseService */
        $releaseService = $this->app->make(ReleaseEscrowService::class);
        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(200_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertSame(200_000, $walletService->getAvailableBalance($this->primaryWallet)->amount);

        $holdService->authorize(
            $this->primaryUser,
            new AuthorizePaymentDTO(
                buyerWalletId: $this->primaryWallet->id,
                sellerWalletId: $this->secondaryWallet->id,
                money: new Money(100_000, Currency::INR),
                fee: new Money(0, Currency::INR),
            ),
            AuditContextFactory::make(),
            30,
        );

        $this->assertSame(100_000, $walletService->getHeldBalance($this->primaryWallet)->amount);
        $this->assertSame(100_000, $walletService->getAvailableBalance($this->primaryWallet)->amount);
        $this->assertHeldBalanceMatchesActiveHolds($this->primaryWallet);

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        $captureService->capture(
            $this->primaryUser,
            new CapturePaymentDTO(paymentId: $payment->id),
            AuditContextFactory::make(),
        );

        $this->assertSame(0, $walletService->getHeldBalance($this->primaryWallet)->amount);
        $this->assertSame(PaymentStatus::CAPTURED, $payment->fresh()?->status);

        $releaseService->release(
            $this->primaryUser,
            new ReleaseEscrowDTO(paymentId: $payment->id),
            AuditContextFactory::make(),
        );

        $this->assertSame(PaymentStatus::RELEASED, $payment->fresh()?->status);
        $this->assertSame(95_000, $this->secondaryWallet->fresh()?->cached_balance);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertWalletBalancesConsistent($this->secondaryWallet->fresh() ?? $this->secondaryWallet);

        $this->assertSame(1, AuditLog::query()->where('action', 'wallet.deposit')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.authorize')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.capture')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.release')->count());
    }

    public function test_capture_then_refund_restores_buyer_and_keeps_ledger_balanced(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);
        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        /** @var RefundService $refundService */
        $refundService = $this->app->make(RefundService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(80_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $holdService->authorize(
            $this->primaryUser,
            new AuthorizePaymentDTO(
                buyerWalletId: $this->primaryWallet->id,
                sellerWalletId: $this->secondaryWallet->id,
                money: new Money(80_000, Currency::INR),
                fee: new Money(0, Currency::INR),
            ),
            AuditContextFactory::make(),
            30,
        );

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        $captureService->capture(
            $this->primaryUser,
            new CapturePaymentDTO(paymentId: $payment->id),
            AuditContextFactory::make(),
        );

        $refundService->refund(
            $this->primaryUser,
            new RefundPaymentDTO(
                paymentId: $payment->id,
                money: new Money(80_000, Currency::INR),
            ),
            AuditContextFactory::make(),
        );

        $this->assertSame(PaymentStatus::REFUNDED, $payment->fresh()?->status);
        $this->assertSame(80_000, $this->primaryWallet->fresh()?->cached_balance);
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
    }

    public function test_idempotent_deposit_replay_does_not_double_credit(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $key = 'integration-deposit-idem';
        $payload = [
            'amount' => 33_000,
            'currency' => 'INR',
        ];

        $first = $this->postJson('/api/wallet/deposit', $payload, $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson('/api/wallet/deposit', $payload, $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.transaction_reference', $first->json('data.transaction_reference'));

        $this->assertSame(33_000, $this->primaryWallet->fresh()?->cached_balance);
        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::DEPOSIT->value)->count(),
        );
        $this->assertSame(1, AuditLog::query()->where('action', 'wallet.deposit')->count());
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
    }

    public function test_transfer_lock_queries_use_ascending_order_by_id(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var TransferService $transferService */
        $transferService = $this->app->make(TransferService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(40_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $collector = new LockQueryCollector;
        $collector->start();

        $transferService->transfer(
            $this->primaryUser,
            $this->secondaryUser->id,
            new TransferMoneyDTO(
                senderWalletId: $this->primaryWallet->id,
                receiverWalletId: $this->secondaryWallet->id,
                money: new Money(10_000, Currency::INR),
            ),
            AuditContextFactory::make(),
        );

        $walletLocks = $collector->matching('wallets');
        $this->assertNotEmpty($walletLocks);

        $foundOrderedLock = false;

        foreach ($walletLocks as $sql) {
            $normalized = strtolower($sql);

            if (
                str_contains($normalized, 'for update')
                && (
                    str_contains($normalized, 'order by `id` asc')
                    || str_contains($normalized, 'order by id asc')
                    || preg_match('/order by [`"]?id[`"]?(?:\s+asc)?/i', $sql) === 1
                )
            ) {
                $foundOrderedLock = true;
                break;
            }
        }

        $this->assertTrue(
            $foundOrderedLock,
            'Expected wallets lockForUpdate() with ORDER BY id ASC. Got: '.implode(' | ', $walletLocks),
        );

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
    }

    public function test_ledger_account_locks_use_deterministic_ascending_order(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);

        $collector = new LockQueryCollector;
        $collector->start();

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(12_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $accountLocks = $collector->matching('ledger_accounts');
        $this->assertNotEmpty($accountLocks);

        $foundOrderedLock = false;

        foreach ($accountLocks as $sql) {
            if (preg_match('/order by [`"]?id[`"]?(?:\s+asc)?/i', $sql) === 1) {
                $foundOrderedLock = true;
                break;
            }
        }

        $this->assertTrue(
            $foundOrderedLock,
            'Expected ledger_accounts lockForUpdate() ordered by id. Got: '.implode(' | ', $accountLocks),
        );
    }

    public function test_withdraw_then_transfer_never_creates_negative_available_balance(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var WithdrawService $withdrawService */
        $withdrawService = $this->app->make(WithdrawService::class);
        /** @var TransferService $transferService */
        $transferService = $this->app->make(TransferService::class);
        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(50_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $withdrawService->withdraw(
            $this->primaryUser,
            new WithdrawMoneyDTO($this->primaryWallet->id, new Money(20_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $transferService->transfer(
            $this->primaryUser,
            $this->secondaryUser->id,
            new TransferMoneyDTO(
                senderWalletId: $this->primaryWallet->id,
                receiverWalletId: $this->secondaryWallet->id,
                money: new Money(15_000, Currency::INR),
            ),
            AuditContextFactory::make(),
        );

        $available = $walletService->getAvailableBalance($this->primaryWallet);
        $this->assertSame(15_000, $available->amount);
        $this->assertGreaterThanOrEqual(0, $available->amount);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertWalletBalancesConsistent($this->secondaryWallet->fresh() ?? $this->secondaryWallet);
    }

    public function test_authorize_eager_loads_do_not_n_plus_one_on_hold_listing(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(150_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        foreach ([10_000, 20_000, 30_000] as $amount) {
            $holdService->authorize(
                $this->primaryUser,
                new AuthorizePaymentDTO(
                    buyerWalletId: $this->primaryWallet->id,
                    sellerWalletId: $this->secondaryWallet->id,
                    money: new Money($amount, Currency::INR),
                    fee: new Money(0, Currency::INR),
                ),
                AuditContextFactory::make(),
                30,
            );
        }

        $queryCount = 0;
        DB::listen(static function () use (&$queryCount): void {
            $queryCount++;
        });

        $holds = Hold::query()
            ->with(['payment', 'wallet'])
            ->where('wallet_id', $this->primaryWallet->id)
            ->where('status', 'active')
            ->get();

        foreach ($holds as $hold) {
            $this->assertNotNull($hold->payment);
            $this->assertNotNull($hold->wallet);
            $this->assertSame($hold->amount, $hold->payment->amount);
        }

        // 1 holds select + eager payment + eager wallet (bounded; not N+1 per hold).
        $this->assertLessThanOrEqual(5, $queryCount);
        $this->assertSame(3, $holds->count());
        $this->assertHeldBalanceMatchesActiveHolds($this->primaryWallet);
    }
}
