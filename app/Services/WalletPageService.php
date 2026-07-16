<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\WalletOverviewResult;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use RuntimeException;

/**
 * Read-only wallet page data (overview + searchable ledger entries).
 * Does not mutate balances, holds, or ledger state.
 */
final class WalletPageService
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    public function overview(User $user): WalletOverviewResult
    {
        $wallet = $this->resolveOwnedWallet($user);
        $balances = $this->walletService->getBalances($wallet);

        return new WalletOverviewResult(
            ledgerBalance: $balances->ledgerBalance->amount,
            heldBalance: $balances->heldBalance->amount,
            availableBalance: $balances->availableBalance->amount,
            currency: $wallet->currency,
            status: $wallet->status,
        );
    }

    /**
     * @return LengthAwarePaginator<int, LedgerEntry>
     */
    public function entries(User $user, string $search, int $perPage = 10): LengthAwarePaginator
    {
        $wallet = $this->resolveOwnedWallet($user);
        $account = $this->resolveWalletLedgerAccount($wallet);

        $query = LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->with('ledgerTransaction')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applySearch($query, $search);

        return $query->paginate(max(1, min($perPage, 100)));
    }

    private function resolveOwnedWallet(User $user): Wallet
    {
        $wallet = $user->wallet;

        if ($wallet === null) {
            throw new UnauthorizedWalletAccessException('Wallet not found for authenticated user.');
        }

        if ($wallet->user_id !== $user->id) {
            throw new UnauthorizedWalletAccessException('Users may only access their own wallet.');
        }

        return $wallet;
    }

    private function resolveWalletLedgerAccount(Wallet $wallet): LedgerAccount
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

    /**
     * @param  Builder<LedgerEntry>  $query
     */
    private function applySearch(Builder $query, string $search): void
    {
        $term = trim($search);

        if ($term === '') {
            return;
        }

        $like = '%'.$this->escapeLike($term).'%';

        $query->whereHas('ledgerTransaction', function ($transactionQuery) use ($like, $term): void {
            $transactionQuery
                ->where('reference', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('transaction_type', 'like', $like)
                ->orWhere('status', 'like', $like);

            if (ctype_digit($term)) {
                $transactionQuery->orWhere('id', (int) $term);
            }
        });
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
