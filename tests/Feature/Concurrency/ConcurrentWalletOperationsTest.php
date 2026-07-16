<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\DepositMoneyDTO;
use App\DTOs\TransferMoneyDTO;
use App\DTOs\WithdrawMoneyDTO;
use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Exceptions\InsufficientFundsException;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Notifications\DepositCompletedNotification;
use App\Notifications\MoneyTransferredNotification;
use App\Notifications\MoneyWithdrawnNotification;
use App\Services\DepositService;
use App\Services\HoldService;
use App\Services\TransferService;
use App\Services\WalletService;
use App\Services\WithdrawService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\AssertsFinancialIntegrity;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Support\AuditContextFactory;
use Tests\Support\ConcurrentAttemptRunner;
use Tests\TestCase;

final class ConcurrentWalletOperationsTest extends TestCase
{
    use AssertsFinancialIntegrity;
    use CreatesFinancialActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_concurrent_deposits_both_succeed_and_conserve_money(): void
    {
        Notification::fake();

        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);

        $amount = new Money(25_000, Currency::INR);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $depositService->deposit(
                $this->primaryUser,
                new DepositMoneyDTO($this->primaryWallet->id, $amount),
                AuditContextFactory::make(),
            ),
            fn () => $depositService->deposit(
                $this->primaryUser,
                new DepositMoneyDTO($this->primaryWallet->id, $amount),
                AuditContextFactory::make(),
            ),
        ]);

        $this->assertSame(2, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertSame(50_000, $this->primaryWallet->fresh()?->cached_balance);
        $this->assertSame(
            2,
            LedgerTransaction::query()->where('transaction_type', TransactionType::DEPOSIT->value)->count(),
        );
        $this->assertSame(2, AuditLog::query()->where('action', 'wallet.deposit')->count());

        Notification::assertSentToTimes($this->primaryUser, DepositCompletedNotification::class, 2);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
    }

    public function test_two_simultaneous_withdrawals_only_one_succeeds(): void
    {
        Notification::fake();

        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var WithdrawService $withdrawService */
        $withdrawService = $this->app->make(WithdrawService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(100_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $withdrawAmount = new Money(100_000, Currency::INR);

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $withdrawService->withdraw(
                $this->primaryUser,
                new WithdrawMoneyDTO($this->primaryWallet->id, $withdrawAmount),
                AuditContextFactory::make(),
            ),
            fn () => $withdrawService->withdraw(
                $this->primaryUser,
                new WithdrawMoneyDTO($this->primaryWallet->id, $withdrawAmount),
                AuditContextFactory::make(),
            ),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InsufficientFundsException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $this->assertSame(0, $this->primaryWallet->fresh()?->cached_balance);
        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::WITHDRAW->value)->count(),
        );
        $this->assertSame(1, AuditLog::query()->where('action', 'wallet.withdraw')->count());

        Notification::assertSentToTimes($this->primaryUser, MoneyWithdrawnNotification::class, 1);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
    }

    public function test_two_simultaneous_transfers_never_overspend(): void
    {
        Notification::fake();

        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var TransferService $transferService */
        $transferService = $this->app->make(TransferService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(100_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $transferAmount = new Money(100_000, Currency::INR);
        $dto = new TransferMoneyDTO(
            senderWalletId: $this->primaryWallet->id,
            receiverWalletId: $this->secondaryWallet->id,
            money: $transferAmount,
        );

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $transferService->transfer(
                $this->primaryUser,
                $this->secondaryUser->id,
                $dto,
                AuditContextFactory::make(),
            ),
            fn () => $transferService->transfer(
                $this->primaryUser,
                $this->secondaryUser->id,
                $dto,
                AuditContextFactory::make(),
            ),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InsufficientFundsException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $this->assertSame(0, $this->primaryWallet->fresh()?->cached_balance);
        $this->assertSame(100_000, $this->secondaryWallet->fresh()?->cached_balance);
        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::TRANSFER->value)->count(),
        );

        Notification::assertSentToTimes($this->primaryUser, MoneyTransferredNotification::class, 1);

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
        $this->assertWalletBalancesConsistent($this->secondaryWallet->fresh() ?? $this->secondaryWallet);
    }

    public function test_two_simultaneous_authorizations_cannot_reserve_more_than_available(): void
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);
        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money(100_000, Currency::INR)),
            AuditContextFactory::make(),
        );

        $dto = new AuthorizePaymentDTO(
            buyerWalletId: $this->primaryWallet->id,
            sellerWalletId: $this->secondaryWallet->id,
            money: new Money(100_000, Currency::INR),
            fee: new Money(0, Currency::INR),
        );

        $outcomes = ConcurrentAttemptRunner::run([
            fn () => $holdService->authorize($this->primaryUser, $dto, AuditContextFactory::make(), 30),
            fn () => $holdService->authorize($this->primaryUser, $dto, AuditContextFactory::make(), 30),
        ]);

        $this->assertSame(1, ConcurrentAttemptRunner::successCount($outcomes));
        $this->assertInstanceOf(
            InsufficientFundsException::class,
            ConcurrentAttemptRunner::exceptions($outcomes)[0] ?? null,
        );

        $this->assertSame(1, Hold::query()->where('status', 'active')->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(100_000, $walletService->getHeldBalance($this->primaryWallet)->amount);
        $this->assertSame(0, $walletService->getAvailableBalance($this->primaryWallet)->amount);
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.authorize')->count());

        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertHeldBalanceMatchesActiveHolds($this->primaryWallet);
        $this->assertWalletBalancesConsistent($this->primaryWallet->fresh() ?? $this->primaryWallet);
    }
}
