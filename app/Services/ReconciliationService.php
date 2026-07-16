<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\ReconciliationReport;
use App\DTOs\ReconciliationResult;
use App\Enums\AccountType;
use App\Enums\EntryType;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\Wallet;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only ledger reconciliation. Never mutates balances or transactions.
 */
final class ReconciliationService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly WalletService $walletService,
    ) {}

    public function reconcile(bool $persistReport = true): ReconciliationResult
    {
        $discrepancies = [];
        $warnings = [];

        $transactionsChecked = $this->checkLedgerTransactionsBalanced($discrepancies);
        $accountsChecked = LedgerAccount::query()->count();
        $walletsChecked = $this->checkWalletBalances($discrepancies, $warnings);
        $this->checkAvailableBalances($discrepancies);
        $holdsChecked = $this->checkActiveHolds($discrepancies, $warnings);
        $this->checkMoneyConservation($discrepancies);
        $this->detectOrphanLedgerEntries($discrepancies);
        $paymentsChecked = $this->detectOrphanPayments($discrepancies, $warnings);
        $this->detectMissingLedgerAccounts($discrepancies);

        $checks = [
            'ledger_balanced' => ! $this->hasPrefix($discrepancies, 'ledger_unbalanced'),
            'wallet_balances_match' => ! $this->hasPrefix($discrepancies, 'wallet_cached_mismatch')
                && ! $this->hasPrefix($discrepancies, 'missing_ledger_account'),
            'holds_valid' => ! $this->hasPrefix($discrepancies, 'hold_'),
            'money_conserved' => ! $this->hasPrefix($discrepancies, 'money_conservation'),
            'no_orphan_entries' => ! $this->hasPrefix($discrepancies, 'orphan_entry'),
            'no_orphan_payments' => ! $this->hasPrefix($discrepancies, 'orphan_payment'),
        ];

        $generatedAt = now()->toIso8601String();

        $report = new ReconciliationReport(
            accountsChecked: $accountsChecked,
            walletsChecked: $walletsChecked,
            paymentsChecked: $paymentsChecked,
            holdsChecked: $holdsChecked,
            transactionsChecked: $transactionsChecked,
            discrepancies: $discrepancies,
            warnings: $warnings,
            checks: $checks,
            generatedAt: $generatedAt,
        );

        $reportPath = null;

        if ($persistReport) {
            $reportPath = $this->storeReport($report);
            $report = new ReconciliationReport(
                accountsChecked: $report->accountsChecked,
                walletsChecked: $report->walletsChecked,
                paymentsChecked: $report->paymentsChecked,
                holdsChecked: $report->holdsChecked,
                transactionsChecked: $report->transactionsChecked,
                discrepancies: $report->discrepancies,
                warnings: $report->warnings,
                checks: $report->checks,
                generatedAt: $report->generatedAt,
                reportPath: $reportPath,
            );
        }

        Log::info('Ledger reconciliation completed.', $report->toArray());

        return new ReconciliationResult(
            report: $report,
            passed: $report->isClean(),
        );
    }

    /**
     * @param  list<string>  $discrepancies
     */
    private function checkLedgerTransactionsBalanced(array &$discrepancies): int
    {
        $checked = 0;

        $transactions = LedgerTransaction::query()
            ->with('ledgerEntries')
            ->orderBy('id')
            ->get();

        foreach ($transactions as $transaction) {
            $checked++;

            $debit = 0;
            $credit = 0;

            foreach ($transaction->ledgerEntries as $entry) {
                if ($entry->entry_type === EntryType::DEBIT) {
                    $debit += $entry->amount;
                } else {
                    $credit += $entry->amount;
                }
            }

            if ($debit !== $credit) {
                $discrepancies[] = sprintf(
                    'ledger_unbalanced: transaction [%d] reference=%s debit=%d credit=%d',
                    $transaction->id,
                    $transaction->reference,
                    $debit,
                    $credit,
                );
            }

            if ($transaction->ledgerEntries->isEmpty()) {
                $discrepancies[] = sprintf(
                    'ledger_unbalanced: transaction [%d] reference=%s has no entries',
                    $transaction->id,
                    $transaction->reference,
                );
            }
        }

        return $checked;
    }

    /**
     * @param  list<string>  $discrepancies
     * @param  list<string>  $warnings
     */
    private function checkWalletBalances(array &$discrepancies, array &$warnings): int
    {
        $checked = 0;

        $wallets = Wallet::query()->orderBy('id')->get();

        foreach ($wallets as $wallet) {
            $checked++;

            $account = LedgerAccount::query()
                ->where('wallet_id', $wallet->id)
                ->first();

            if ($account === null) {
                continue;
            }

            $ledgerBalance = $this->ledgerService->getAccountBalance($account);

            if ($wallet->cached_balance !== $ledgerBalance->amount) {
                $discrepancies[] = sprintf(
                    'wallet_cached_mismatch: wallet [%d] cached=%d ledger=%d',
                    $wallet->id,
                    $wallet->cached_balance,
                    $ledgerBalance->amount,
                );
            }

            if ($wallet->currency !== $account->currency) {
                $warnings[] = sprintf(
                    'wallet_currency_mismatch: wallet [%d] currency=%s account_currency=%s',
                    $wallet->id,
                    $wallet->currency->value,
                    $account->currency->value,
                );
            }
        }

        return $checked;
    }

    /**
     * @param  list<string>  $discrepancies
     */
    private function checkAvailableBalances(array &$discrepancies): void
    {
        $wallets = Wallet::query()->orderBy('id')->get();

        foreach ($wallets as $wallet) {
            $account = LedgerAccount::query()
                ->where('wallet_id', $wallet->id)
                ->first();

            if ($account === null) {
                continue;
            }

            $ledgerBalance = $this->ledgerService->getAccountBalance($account);
            $heldBalance = $this->walletService->getHeldBalance($wallet);
            $availableBalance = $this->walletService->getAvailableBalance($wallet);
            $expectedAvailable = $ledgerBalance->amount - $heldBalance->amount;

            if ($availableBalance->amount !== $expectedAvailable) {
                $discrepancies[] = sprintf(
                    'available_balance_mismatch: wallet [%d] available=%d expected=%d (ledger=%d holds=%d)',
                    $wallet->id,
                    $availableBalance->amount,
                    $expectedAvailable,
                    $ledgerBalance->amount,
                    $heldBalance->amount,
                );
            }

            if ($heldBalance->amount > $ledgerBalance->amount) {
                $discrepancies[] = sprintf(
                    'hold_over_reserved: wallet [%d] held=%d exceeds ledger=%d',
                    $wallet->id,
                    $heldBalance->amount,
                    $ledgerBalance->amount,
                );
            }
        }
    }

    /**
     * @param  list<string>  $discrepancies
     * @param  list<string>  $warnings
     */
    private function checkActiveHolds(array &$discrepancies, array &$warnings): int
    {
        $checked = 0;

        $holds = Hold::query()
            ->where('status', HoldStatus::ACTIVE)
            ->orderBy('id')
            ->get();

        foreach ($holds as $hold) {
            $checked++;

            if ($hold->amount <= 0) {
                $discrepancies[] = sprintf(
                    'hold_invalid_amount: hold [%d] amount=%d must be positive reserved amount',
                    $hold->id,
                    $hold->amount,
                );
            }

            $wallet = Wallet::query()->find($hold->wallet_id);

            if ($wallet === null) {
                $discrepancies[] = sprintf(
                    'hold_orphan_wallet: hold [%d] references missing wallet [%d]',
                    $hold->id,
                    $hold->wallet_id,
                );

                continue;
            }

            $payment = Payment::query()->find($hold->payment_id);

            if ($payment === null) {
                $discrepancies[] = sprintf(
                    'hold_orphan_payment: hold [%d] references missing payment [%d]',
                    $hold->id,
                    $hold->payment_id,
                );

                continue;
            }

            if ($hold->amount !== $payment->amount) {
                $discrepancies[] = sprintf(
                    'hold_reserved_mismatch: hold [%d] amount=%d does not equal payment [%d] reserved amount=%d',
                    $hold->id,
                    $hold->amount,
                    $payment->id,
                    $payment->amount,
                );
            }

            if ($payment->hold_id !== $hold->id) {
                $warnings[] = sprintf(
                    'hold_payment_link: hold [%d] is ACTIVE but payment [%d] hold_id=%s',
                    $hold->id,
                    $payment->id,
                    $payment->hold_id === null ? 'null' : (string) $payment->hold_id,
                );
            }

            if ($payment->status !== PaymentStatus::AUTHORIZED) {
                $warnings[] = sprintf(
                    'hold_payment_status: hold [%d] is ACTIVE but payment [%d] status=%s',
                    $hold->id,
                    $payment->id,
                    $payment->status->value,
                );
            }
        }

        return $checked;
    }

    /**
     * Double-entry conservation: sum(debits − credits) across all system
     * account types must be zero per currency.
     *
     * @param  list<string>  $discrepancies
     */
    private function checkMoneyConservation(array &$discrepancies): void
    {
        /** @var array<string, array{world: int, wallet: int, escrow: int, platform_fee: int, total: int}> $byCurrency */
        $byCurrency = [];

        $accounts = LedgerAccount::query()->orderBy('id')->get();

        foreach ($accounts as $account) {
            $balance = $this->ledgerService->getAccountBalance($account)->amount;
            $currency = $account->currency->value;

            if (! isset($byCurrency[$currency])) {
                $byCurrency[$currency] = [
                    'world' => 0,
                    'wallet' => 0,
                    'escrow' => 0,
                    'platform_fee' => 0,
                    'total' => 0,
                ];
            }

            $byCurrency[$currency]['total'] += $balance;

            match ($account->type) {
                AccountType::WORLD => $byCurrency[$currency]['world'] += $balance,
                AccountType::WALLET => $byCurrency[$currency]['wallet'] += $balance,
                AccountType::ESCROW => $byCurrency[$currency]['escrow'] += $balance,
                AccountType::PLATFORM_FEE => $byCurrency[$currency]['platform_fee'] += $balance,
            };
        }

        foreach ($byCurrency as $currency => $totals) {
            if ($totals['total'] !== 0) {
                $discrepancies[] = sprintf(
                    'money_conservation: currency=%s total=%d (world=%d wallet=%d escrow=%d platform_fee=%d) — money must not disappear',
                    $currency,
                    $totals['total'],
                    $totals['world'],
                    $totals['wallet'],
                    $totals['escrow'],
                    $totals['platform_fee'],
                );
            }
        }
    }

    /**
     * @param  list<string>  $discrepancies
     */
    private function detectOrphanLedgerEntries(array &$discrepancies): void
    {
        $entries = LedgerEntry::query()->orderBy('id')->get();

        foreach ($entries as $entry) {
            $transactionExists = LedgerTransaction::query()
                ->whereKey($entry->ledger_transaction_id)
                ->exists();

            if (! $transactionExists) {
                $discrepancies[] = sprintf(
                    'orphan_entry: entry [%d] references missing transaction [%d]',
                    $entry->id,
                    $entry->ledger_transaction_id,
                );
            }

            $accountExists = LedgerAccount::query()
                ->whereKey($entry->ledger_account_id)
                ->exists();

            if (! $accountExists) {
                $discrepancies[] = sprintf(
                    'orphan_entry: entry [%d] references missing account [%d]',
                    $entry->id,
                    $entry->ledger_account_id,
                );
            }
        }
    }

    /**
     * @param  list<string>  $discrepancies
     * @param  list<string>  $warnings
     */
    private function detectOrphanPayments(array &$discrepancies, array &$warnings): int
    {
        $checked = 0;

        $payments = Payment::query()->orderBy('id')->get();

        foreach ($payments as $payment) {
            $checked++;

            $buyerExists = Wallet::query()->whereKey($payment->buyer_wallet_id)->exists();
            $sellerExists = Wallet::query()->whereKey($payment->seller_wallet_id)->exists();

            if (! $buyerExists) {
                $discrepancies[] = sprintf(
                    'orphan_payment: payment [%d] missing buyer wallet [%d]',
                    $payment->id,
                    $payment->buyer_wallet_id,
                );
            }

            if (! $sellerExists) {
                $discrepancies[] = sprintf(
                    'orphan_payment: payment [%d] missing seller wallet [%d]',
                    $payment->id,
                    $payment->seller_wallet_id,
                );
            }

            if ($payment->hold_id !== null) {
                $holdExists = Hold::query()->whereKey($payment->hold_id)->exists();

                if (! $holdExists) {
                    $discrepancies[] = sprintf(
                        'orphan_payment: payment [%d] references missing hold [%d]',
                        $payment->id,
                        $payment->hold_id,
                    );
                }
            } elseif ($payment->status === PaymentStatus::AUTHORIZED) {
                $warnings[] = sprintf(
                    'orphan_payment: AUTHORIZED payment [%d] has no hold_id',
                    $payment->id,
                );
            }
        }

        return $checked;
    }

    /**
     * @param  list<string>  $discrepancies
     */
    private function detectMissingLedgerAccounts(array &$discrepancies): void
    {
        $wallets = Wallet::query()->orderBy('id')->get();

        foreach ($wallets as $wallet) {
            $exists = LedgerAccount::query()
                ->where('wallet_id', $wallet->id)
                ->where('type', AccountType::WALLET)
                ->exists();

            if (! $exists) {
                $discrepancies[] = sprintf(
                    'missing_ledger_account: wallet [%d] has no WALLET ledger account',
                    $wallet->id,
                );
            }
        }
    }

    /**
     * @param  list<string>  $items
     */
    private function hasPrefix(array $items, string $prefix): bool
    {
        foreach ($items as $item) {
            if (str_starts_with($item, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function storeReport(ReconciliationReport $report): string
    {
        $path = sprintf(
            'reconciliation/%s.json',
            now()->format('Y-m-d_His'),
        );

        Storage::disk('local')->put(
            $path,
            (string) json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );

        return $path;
    }
}
