<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\WalletBalances;
use App\Enums\HoldStatus;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

final class WalletService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
    ) {}

    /**
     * Ledger, held, and available balances in a single pass (no duplicate ledger/hold reads).
     */
    public function getBalances(Wallet $wallet): WalletBalances
    {
        $ledgerBalance = $this->getLedgerBalance($wallet);

        /** @var stdClass|null $holdStats */
        $holdStats = Hold::query()
            ->where('wallet_id', $wallet->id)
            ->where('status', HoldStatus::ACTIVE)
            ->toBase()
            ->selectRaw('COUNT(*) as hold_count, COALESCE(SUM(amount), 0) as held_amount')
            ->first();

        if ($holdStats === null) {
            $heldAmount = 0;
            $activeHoldCount = 0;
        } else {
            $heldAmount = $this->toInt($holdStats->held_amount);
            $activeHoldCount = $this->toInt($holdStats->hold_count);
        }

        $heldBalance = new Money($heldAmount, $wallet->currency);
        $availableBalance = new Money(
            $ledgerBalance->amount - $heldAmount,
            $wallet->currency,
        );

        return new WalletBalances(
            ledgerBalance: $ledgerBalance,
            heldBalance: $heldBalance,
            availableBalance: $availableBalance,
            activeHoldCount: $activeHoldCount,
        );
    }

    /**
     * Ledger balance derived solely from journal entries (never from cache).
     */
    public function getLedgerBalance(Wallet $wallet): Money
    {
        $account = $this->resolveLedgerAccount($wallet);

        return $this->ledgerService->getAccountBalance($account);
    }

    /**
     * Available balance = ledger balance − active holds.
     */
    public function getAvailableBalance(Wallet $wallet): Money
    {
        return $this->getBalances($wallet)->availableBalance;
    }

    /**
     * Sum of ACTIVE hold amounts for the wallet.
     */
    public function getHeldBalance(Wallet $wallet): Money
    {
        $heldAmount = (int) Hold::query()
            ->where('wallet_id', $wallet->id)
            ->where('status', HoldStatus::ACTIVE)
            ->sum('amount');

        return new Money($heldAmount, $wallet->currency);
    }

    /**
     * Refresh wallet.cached_balance from the ledger (source of truth).
     *
     * When locking multiple wallets in a single transaction (e.g. transfers),
     * always acquire lockForUpdate() locks in ascending primary-key order to
     * prevent deadlocks (same rule as LedgerService account locking).
     */
    public function recalculateBalance(Wallet $wallet): Money
    {
        return DB::transaction(function () use ($wallet): Money {
            /** @var Wallet $lockedWallet */
            $lockedWallet = Wallet::query()
                ->whereKey($wallet->id)
                ->lockForUpdate()
                ->firstOrFail();

            $balance = $this->getLedgerBalance($lockedWallet);

            $lockedWallet->forceFill([
                'cached_balance' => $balance->amount,
            ])->save();

            $wallet->forceFill([
                'cached_balance' => $balance->amount,
            ]);

            return $balance;
        });
    }

    private function resolveLedgerAccount(Wallet $wallet): LedgerAccount
    {
        $account = $wallet->ledgerAccount;

        if ($account === null) {
            $account = LedgerAccount::query()
                ->where('wallet_id', $wallet->id)
                ->first();
        }

        if ($account === null) {
            throw new RuntimeException(
                sprintf('Wallet [%d] does not have a ledger account.', $wallet->id),
            );
        }

        return $account;
    }

    private function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }
}
