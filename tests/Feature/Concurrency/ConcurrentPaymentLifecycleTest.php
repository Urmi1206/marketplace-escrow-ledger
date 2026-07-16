<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\DepositMoneyDTO;
use App\DTOs\RefundPaymentDTO;
use App\DTOs\ReleaseEscrowDTO;
use App\DTOs\ReverseTransactionDTO;
use App\Enums\Currency;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Exceptions\InvalidPaymentStateException;
use App\Exceptions\InvalidTransactionStateException;
use App\Models\AuditLog;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Notifications\EscrowReleasedNotification;
use App\Notifications\PaymentCapturedNotification;
use App\Notifications\PaymentRefundedNotification;
use App\Notifications\TransactionReversedNotification;
use App\Services\CapturePaymentService;
use App\Services\DepositService;
use App\Services\HoldService;
use App\Services\RefundService;
use App\Services\ReleaseEscrowService;
use App\Services\ReversalService;
use App\Services\WalletService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\AssertsFinancialIntegrity;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Support\AuditContextFactory;
use Tests\Support\ConcurrentAttemptRunner;
use Tests\TestCase;

final class ConcurrentPaymentLifecycleTest extends TestCase
{
    use AssertsFinancialIntegrity;
    use CreatesFinancialActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.platform_fee_percent' => 5]);
        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_duplicate_capture_requests_execute_only_once(): void
    {
        Notification::fake();

        $payment = $this->authorizePayment(80_000);

        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        $dto = new CapturePaymentDTO(paymentId: $payment->id);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $captureService->capture($this->primaryUser, $dto, AuditContextFactory::make()),
            fn () => $captureService->capture($this->primaryUser, $dto, AuditContextFactory::make()),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InvalidPaymentStateException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $this->assertSame(PaymentStatus::CAPTURED, $payment->fresh()?->status);
        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::ESCROW->value)->count(),
        );
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.capture')->count());
        Notification::assertSentToTimes($this->primaryUser, PaymentCapturedNotification::class, 1);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
    }

    public function test_duplicate_release_requests_execute_only_once(): void
    {
        Notification::fake();

        $payment = $this->capturePayment(90_000);

        /** @var ReleaseEscrowService $releaseService */
        $releaseService = $this->app->make(ReleaseEscrowService::class);
        $dto = new ReleaseEscrowDTO(paymentId: $payment->id);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $releaseService->release($this->primaryUser, $dto, AuditContextFactory::make()),
            fn () => $releaseService->release($this->primaryUser, $dto, AuditContextFactory::make()),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InvalidPaymentStateException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $this->assertSame(PaymentStatus::RELEASED, $payment->fresh()?->status);
        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::RELEASE->value)->count(),
        );
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.release')->count());
        Notification::assertSentTo($this->secondaryUser, EscrowReleasedNotification::class);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->secondaryWallet->fresh() ?? $this->secondaryWallet);
    }

    public function test_duplicate_refunds_cannot_refund_twice(): void
    {
        Notification::fake();

        $payment = $this->capturePayment(70_000);

        /** @var RefundService $refundService */
        $refundService = $this->app->make(RefundService::class);
        $dto = new RefundPaymentDTO(
            paymentId: $payment->id,
            money: new Money(70_000, Currency::INR),
        );

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $refundService->refund($this->primaryUser, $dto, AuditContextFactory::make()),
            fn () => $refundService->refund($this->primaryUser, $dto, AuditContextFactory::make()),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InvalidPaymentStateException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $this->assertSame(PaymentStatus::REFUNDED, $payment->fresh()?->status);
        $this->assertSame(70_000, $payment->fresh()?->refunded_amount);
        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::REFUND->value)->count(),
        );
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.refund')->count());
        Notification::assertSentToTimes($this->primaryUser, PaymentRefundedNotification::class, 1);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
    }

    public function test_duplicate_reversals_execute_only_once(): void
    {
        Notification::fake();

        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(55_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        /** @var LedgerTransaction $transaction */
        $transaction = LedgerTransaction::query()
            ->where('transaction_type', TransactionType::DEPOSIT->value)
            ->latest('id')
            ->firstOrFail();

        /** @var ReversalService $reversalService */
        $reversalService = $this->app->make(ReversalService::class);
        $dto = new ReverseTransactionDTO(transactionId: $transaction->id);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $reversalService->reverse($this->primaryUser, $dto, AuditContextFactory::make()),
            fn () => $reversalService->reverse($this->primaryUser, $dto, AuditContextFactory::make()),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InvalidTransactionStateException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $this->assertSame(TransactionStatus::REVERSED, $transaction->fresh()?->status);
        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::REVERSAL->value)->count(),
        );
        $this->assertSame(1, AuditLog::query()->where('action', 'ledger.reverse')->count());
        Notification::assertSentToTimes($this->primaryUser, TransactionReversedNotification::class, 1);

        $this->assertSame(0, $this->primaryWallet->fresh()?->cached_balance);
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
    }

    private function authorizePayment(int $amount): Payment
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money($amount, Currency::INR)),
            AuditContextFactory::make(),
        );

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

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        return $payment;
    }

    private function capturePayment(int $amount): Payment
    {
        $payment = $this->authorizePayment($amount);

        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        $captureService->capture(
            $this->primaryUser,
            new CapturePaymentDTO(paymentId: $payment->id),
            AuditContextFactory::make(),
        );

        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);
        $this->assertSame(0, $walletService->getHeldBalance($this->primaryWallet)->amount);

        return $payment->fresh() ?? $payment;
    }
}
