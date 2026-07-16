<?php

declare(strict_types=1);

namespace Tests\Feature\Integrity;

use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\DepositMoneyDTO;
use App\DTOs\RefundPaymentDTO;
use App\DTOs\ReleaseEscrowDTO;
use App\DTOs\ReverseTransactionDTO;
use App\DTOs\TransferMoneyDTO;
use App\DTOs\VoidAuthorizationDTO;
use App\DTOs\WithdrawMoneyDTO;
use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Services\CapturePaymentService;
use App\Services\DepositService;
use App\Services\HoldService;
use App\Services\RefundService;
use App\Services\ReleaseEscrowService;
use App\Services\ReversalService;
use App\Services\TransferService;
use App\Services\VoidAuthorizationService;
use App\Services\WithdrawService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssertsFinancialIntegrity;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Support\AuditContextFactory;
use Tests\TestCase;

/**
 * Explicit coverage for ledger balance, money conservation, and non-negative wallets
 * across mixed wallet/payment operations.
 */
final class FinancialInvariantsTest extends TestCase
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

    public function test_mixed_operations_keep_ledger_balanced_money_conserved_and_non_negative_wallets(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var WithdrawService $withdrawService */
        $withdrawService = $this->app->make(WithdrawService::class);
        /** @var TransferService $transferService */
        $transferService = $this->app->make(TransferService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);
        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        /** @var VoidAuthorizationService $voidService */
        $voidService = $this->app->make(VoidAuthorizationService::class);
        /** @var RefundService $refundService */
        $refundService = $this->app->make(RefundService::class);
        /** @var ReleaseEscrowService $releaseService */
        $releaseService = $this->app->make(ReleaseEscrowService::class);
        /** @var ReversalService $reversalService */
        $reversalService = $this->app->make(ReversalService::class);

        $audit = AuditContextFactory::make();

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(200_000, Currency::INR)),
            $audit,
        );

        $withdrawService->withdraw(
            $this->primaryUser,
            new WithdrawMoneyDTO($this->primaryWallet->id, new Money(20_000, Currency::INR)),
            $audit,
        );

        $transferService->transfer(
            $this->primaryUser,
            $this->secondaryUser->id,
            new TransferMoneyDTO(
                senderWalletId: $this->primaryWallet->id,
                receiverWalletId: $this->secondaryWallet->id,
                money: new Money(30_000, Currency::INR),
            ),
            $audit,
            'integrity transfer',
        );

        $holdService->authorize(
            $this->primaryUser,
            new AuthorizePaymentDTO(
                buyerWalletId: $this->primaryWallet->id,
                sellerWalletId: $this->secondaryWallet->id,
                money: new Money(25_000, Currency::INR),
                fee: new Money(0, Currency::INR),
            ),
            $audit,
            30,
        );

        /** @var Payment $toVoid */
        $toVoid = Payment::query()->latest('id')->firstOrFail();
        $voidService->void(
            $this->primaryUser,
            new VoidAuthorizationDTO(paymentId: $toVoid->id),
            $audit,
        );

        $holdService->authorize(
            $this->primaryUser,
            new AuthorizePaymentDTO(
                buyerWalletId: $this->primaryWallet->id,
                sellerWalletId: $this->secondaryWallet->id,
                money: new Money(40_000, Currency::INR),
                fee: new Money(0, Currency::INR),
            ),
            $audit,
            30,
        );

        /** @var Payment $toRefund */
        $toRefund = Payment::query()->latest('id')->firstOrFail();
        $captureService->capture(
            $this->primaryUser,
            new CapturePaymentDTO(paymentId: $toRefund->id),
            $audit,
        );
        $refundService->refund(
            $this->primaryUser,
            new RefundPaymentDTO(
                paymentId: $toRefund->id,
                money: new Money(15_000, Currency::INR),
            ),
            $audit,
        );

        $holdService->authorize(
            $this->primaryUser,
            new AuthorizePaymentDTO(
                buyerWalletId: $this->primaryWallet->id,
                sellerWalletId: $this->secondaryWallet->id,
                money: new Money(35_000, Currency::INR),
                fee: new Money(0, Currency::INR),
            ),
            $audit,
            30,
        );

        /** @var Payment $toRelease */
        $toRelease = Payment::query()->latest('id')->firstOrFail();
        $captureService->capture(
            $this->primaryUser,
            new CapturePaymentDTO(paymentId: $toRelease->id),
            $audit,
        );
        $releaseService->release(
            $this->primaryUser,
            new ReleaseEscrowDTO(paymentId: $toRelease->id),
            $audit,
        );

        /** @var LedgerTransaction $transferTx */
        $transferTx = LedgerTransaction::query()
            ->where('transaction_type', TransactionType::TRANSFER->value)
            ->orderBy('id')
            ->firstOrFail();

        $reversalService->reverse(
            $this->primaryUser,
            new ReverseTransactionDTO(transactionId: $transferTx->id),
            $audit,
        );

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertWalletBalancesConsistent($this->secondaryWallet->fresh() ?? $this->secondaryWallet);
        $this->assertHeldBalanceMatchesActiveHolds($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertGreaterThanOrEqual(0, $this->primaryWallet->fresh()?->cached_balance ?? -1);
        $this->assertGreaterThanOrEqual(0, $this->secondaryWallet->fresh()?->cached_balance ?? -1);
    }
}
