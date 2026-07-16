<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\DepositMoneyDTO;
use App\DTOs\RefundPaymentDTO;
use App\DTOs\ReleaseEscrowDTO;
use App\DTOs\VoidAuthorizationDTO;
use App\DTOs\WithdrawMoneyDTO;
use App\Enums\Currency;
use App\Enums\PaymentStatus;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidPaymentStateException;
use App\Models\Payment;
use App\Services\CapturePaymentService;
use App\Services\DepositService;
use App\Services\HoldService;
use App\Services\RefundService;
use App\Services\ReleaseEscrowService;
use App\Services\VoidAuthorizationService;
use App\Services\WithdrawService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssertsFinancialIntegrity;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Support\AuditContextFactory;
use Tests\Support\ConcurrentAttemptRunner;
use Tests\TestCase;

/**
 * Cross-operation races that can leave wallets negative or double-spend escrow.
 */
final class CrossOperationRaceTest extends TestCase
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

    public function test_capture_and_void_race_only_one_succeeds(): void
    {
        $payment = $this->authorizePayment(75_000);

        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        /** @var VoidAuthorizationService $voidService */
        $voidService = $this->app->make(VoidAuthorizationService::class);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $captureService->capture(
                $this->primaryUser,
                new CapturePaymentDTO(paymentId: $payment->id),
                AuditContextFactory::make(),
            ),
            fn () => $voidService->void(
                $this->primaryUser,
                new VoidAuthorizationDTO(paymentId: $payment->id),
                AuditContextFactory::make(),
            ),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InvalidPaymentStateException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $status = $payment->fresh()?->status;
        $this->assertContains($status, [PaymentStatus::CAPTURED, PaymentStatus::VOIDED]);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertHeldBalanceMatchesActiveHolds($this->primaryWallet->fresh() ?? $this->primaryWallet);
    }

    public function test_release_and_refund_race_only_one_succeeds(): void
    {
        $payment = $this->capturePayment(90_000);

        /** @var ReleaseEscrowService $releaseService */
        $releaseService = $this->app->make(ReleaseEscrowService::class);
        /** @var RefundService $refundService */
        $refundService = $this->app->make(RefundService::class);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $releaseService->release(
                $this->primaryUser,
                new ReleaseEscrowDTO(paymentId: $payment->id),
                AuditContextFactory::make(),
            ),
            fn () => $refundService->refund(
                $this->primaryUser,
                new RefundPaymentDTO(
                    paymentId: $payment->id,
                    money: new Money(90_000, Currency::INR),
                ),
                AuditContextFactory::make(),
            ),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InvalidPaymentStateException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $status = $payment->fresh()?->status;
        $this->assertContains($status, [PaymentStatus::RELEASED, PaymentStatus::REFUNDED]);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertWalletBalancesConsistent($this->secondaryWallet->fresh() ?? $this->secondaryWallet);
    }

    public function test_authorize_and_withdraw_race_cannot_overspend_available(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(100_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);
        /** @var WithdrawService $withdrawService */
        $withdrawService = $this->app->make(WithdrawService::class);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $holdService->authorize(
                $this->primaryUser,
                new AuthorizePaymentDTO(
                    buyerWalletId: $this->primaryWallet->id,
                    sellerWalletId: $this->secondaryWallet->id,
                    money: new Money(70_000, Currency::INR),
                    fee: new Money(0, Currency::INR),
                ),
                AuditContextFactory::make(),
                30,
            ),
            fn () => $withdrawService->withdraw(
                $this->primaryUser,
                new WithdrawMoneyDTO(
                    walletId: $this->primaryWallet->id,
                    money: new Money(70_000, Currency::INR),
                ),
                AuditContextFactory::make(),
            ),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));

        $exceptions = ConcurrentAttemptRunner::exceptions($outcomes);
        $this->assertNotEmpty($exceptions);
        $this->assertTrue(
            $exceptions[0] instanceof InsufficientFundsException
            || $exceptions[0] instanceof InvalidPaymentStateException
            || $exceptions[0] instanceof \RuntimeException,
        );

        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertHeldBalanceMatchesActiveHolds($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertGreaterThanOrEqual(0, $this->primaryWallet->fresh()?->cached_balance ?? -1);
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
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

        return $payment->fresh() ?? $payment;
    }
}
