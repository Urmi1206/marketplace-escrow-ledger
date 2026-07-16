<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\Ledger\LedgerEntryData;
use App\DTOs\WithdrawMoneyDTO;
use App\DTOs\WithdrawResult;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\TransactionType;
use App\Events\MoneyWithdrawn;
use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\InsufficientFundsException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class WithdrawService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly WalletService $walletService,
    ) {}

    public function withdraw(User $user, WithdrawMoneyDTO $dto, AuditContext $auditContext): WithdrawResult
    {
        return DB::transaction(function () use ($user, $dto, $auditContext): WithdrawResult {
            /** @var Wallet $wallet */
            $wallet = Wallet::query()
                ->whereKey($dto->walletId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($wallet->currency !== $dto->money->currency) {
                throw new CurrencyMismatchException(
                    sprintf(
                        'Currency mismatch: wallet=%s request=%s.',
                        $wallet->currency->value,
                        $dto->money->currency->value,
                    ),
                );
            }

            if (! $dto->money->isPositive()) {
                throw new RuntimeException('Withdrawal amount must be greater than zero.');
            }

            $availableBalance = $this->walletService->getAvailableBalance($wallet);

            if ($availableBalance->isLessThan($dto->money)) {
                throw new InsufficientFundsException(
                    sprintf(
                        'Insufficient available balance: available=%d requested=%d.',
                        $availableBalance->amount,
                        $dto->money->amount,
                    ),
                );
            }

            $walletAccount = $this->resolveWalletLedgerAccount($wallet);
            $worldAccount = $this->resolveWorldAccount($dto->money->currency);

            $transaction = $this->ledgerService->createTransaction(
                type: TransactionType::WITHDRAW,
                entries: [
                    new LedgerEntryData(
                        ledgerAccountId: $walletAccount->id,
                        entryType: EntryType::CREDIT,
                        money: $dto->money,
                    ),
                    new LedgerEntryData(
                        ledgerAccountId: $worldAccount->id,
                        entryType: EntryType::DEBIT,
                        money: $dto->money,
                    ),
                ],
                description: 'Wallet withdrawal',
                createdBy: $user->id,
            );

            $this->walletService->recalculateBalance($wallet);

            $ledgerBalance = $this->walletService->getLedgerBalance($wallet);
            $availableBalance = $this->walletService->getAvailableBalance($wallet);

            AuditLog::query()->create([
                'user_id' => $user->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $user->id,
                'action' => 'wallet.withdraw',
                'entity' => 'ledger_transaction',
                'entity_id' => $transaction->id,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'wallet_id' => $wallet->id,
                    'amount' => $dto->money->amount,
                    'currency' => $dto->money->currency->value,
                    'transaction_reference' => $transaction->reference,
                ],
            ]);

            MoneyWithdrawn::dispatch($user, $wallet->fresh() ?? $wallet, $transaction, $dto->money);

            return new WithdrawResult(
                transactionReference: $transaction->reference,
                ledgerBalance: $ledgerBalance,
                availableBalance: $availableBalance,
            );
        });
    }

    private function resolveWalletLedgerAccount(Wallet $wallet): LedgerAccount
    {
        $account = LedgerAccount::query()
            ->where('wallet_id', $wallet->id)
            ->first();

        if ($account === null) {
            throw new RuntimeException(
                sprintf('Wallet [%d] does not have a ledger account.', $wallet->id),
            );
        }

        return $account;
    }

    private function resolveWorldAccount(Currency $currency): LedgerAccount
    {
        /** @var LedgerAccount $account */
        $account = LedgerAccount::query()->firstOrCreate(
            [
                'type' => AccountType::WORLD,
                'currency' => $currency,
                'is_system' => true,
            ],
            [
                'wallet_id' => null,
                'name' => 'World',
            ],
        );

        return $account;
    }
}
