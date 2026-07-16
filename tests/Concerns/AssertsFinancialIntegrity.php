<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\HoldStatus;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Services\LedgerService;
use App\Services\WalletService;

trait AssertsFinancialIntegrity
{
    protected function assertLedgerDebitsEqualCredits(): void
    {
        $debitTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');

        $creditTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        $this->assertSame(
            $debitTotal,
            $creditTotal,
            sprintf('Ledger unbalanced: debit=%d credit=%d', $debitTotal, $creditTotal),
        );
    }

    protected function assertMoneyConserved(?Currency $currency = null): void
    {
        /** @var LedgerService $ledgerService */
        $ledgerService = $this->app->make(LedgerService::class);

        $query = LedgerAccount::query()->orderBy('id');

        if ($currency !== null) {
            $query->where('currency', $currency);
        }

        $total = 0;

        foreach ($query->get() as $account) {
            $total += $ledgerService->getAccountBalance($account)->amount;
        }

        $this->assertSame(
            0,
            $total,
            sprintf('Money conservation violated: system total balance=%d', $total),
        );
    }

    protected function assertWalletBalancesConsistent(Wallet $wallet): void
    {
        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);

        $wallet->refresh();

        $ledger = $walletService->getLedgerBalance($wallet);
        $held = $walletService->getHeldBalance($wallet);
        $available = $walletService->getAvailableBalance($wallet);

        $this->assertSame(
            $ledger->amount,
            $wallet->cached_balance,
            sprintf('Wallet [%d] cached_balance mismatch', $wallet->id),
        );

        $this->assertSame(
            $ledger->amount - $held->amount,
            $available->amount,
            sprintf('Wallet [%d] available balance mismatch', $wallet->id),
        );

        $this->assertGreaterThanOrEqual(
            0,
            $available->amount,
            sprintf('Wallet [%d] available balance is negative', $wallet->id),
        );

        $this->assertGreaterThanOrEqual(
            0,
            $held->amount,
            sprintf('Wallet [%d] held balance is negative', $wallet->id),
        );

        $this->assertLessThanOrEqual(
            $ledger->amount,
            $held->amount,
            sprintf('Wallet [%d] held exceeds ledger balance', $wallet->id),
        );
    }

    protected function assertHeldBalanceMatchesActiveHolds(Wallet $wallet): void
    {
        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);

        $expected = (int) Hold::query()
            ->where('wallet_id', $wallet->id)
            ->where('status', HoldStatus::ACTIVE)
            ->sum('amount');

        $this->assertSame(
            $expected,
            $walletService->getHeldBalance($wallet)->amount,
        );
    }
}
