<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\CapturePaymentResult;
use App\DTOs\Ledger\LedgerEntryData;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Events\PaymentCaptured;
use App\Exceptions\InvalidPaymentStateException;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CapturePaymentService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly WalletService $walletService,
    ) {}

    /**
     * Capture an authorized payment: move funds from buyer wallet into escrow.
     * Buyer CREDIT / Escrow DEBIT. Hold becomes CAPTURED (no longer active).
     */
    public function capture(
        User $buyer,
        CapturePaymentDTO $dto,
        AuditContext $auditContext,
    ): CapturePaymentResult {
        return DB::transaction(function () use ($buyer, $dto, $auditContext): CapturePaymentResult {
            /** @var Payment $payment */
            $payment = Payment::query()
                ->whereKey($dto->paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->hold_id === null) {
                throw new InvalidPaymentStateException('Payment has no associated hold.');
            }

            /** @var Hold $hold */
            $hold = Hold::query()
                ->whereKey($payment->hold_id)
                ->lockForUpdate()
                ->firstOrFail();

            $buyerWallet = Wallet::query()
                ->whereKey($payment->buyer_wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($buyerWallet->user_id !== $buyer->id) {
                throw new UnauthorizedWalletAccessException(
                    'Payment does not belong to the authenticated buyer.',
                );
            }

            if ($payment->status !== PaymentStatus::AUTHORIZED) {
                throw new InvalidPaymentStateException(
                    sprintf(
                        'Only AUTHORIZED payments can be captured. Current status: %s.',
                        $payment->status->value,
                    ),
                );
            }

            if ($hold->status !== HoldStatus::ACTIVE) {
                throw new InvalidPaymentStateException(
                    sprintf(
                        'Hold must be ACTIVE to capture. Current status: %s.',
                        $hold->status->value,
                    ),
                );
            }

            if ($hold->expires_at !== null && $hold->expires_at->isPast()) {
                throw new InvalidPaymentStateException('Hold has expired and cannot be captured.');
            }

            if ($hold->amount !== $payment->amount) {
                throw new InvalidPaymentStateException(
                    'Hold amount does not match the authorized payment amount.',
                );
            }

            $amount = new Money($payment->amount, $payment->currency);
            $buyerAccount = $this->resolveWalletLedgerAccount($buyerWallet);
            $escrowAccount = $this->resolveEscrowAccount($payment->currency);

            $transaction = $this->ledgerService->createTransaction(
                type: TransactionType::ESCROW,
                entries: [
                    new LedgerEntryData(
                        ledgerAccountId: $buyerAccount->id,
                        entryType: EntryType::CREDIT,
                        money: $amount,
                    ),
                    new LedgerEntryData(
                        ledgerAccountId: $escrowAccount->id,
                        entryType: EntryType::DEBIT,
                        money: $amount,
                    ),
                ],
                description: sprintf('Capture payment %s', $payment->reference),
                createdBy: $buyer->id,
            );

            $capturedAt = now();

            $payment->forceFill([
                'status' => PaymentStatus::CAPTURED,
                'captured_at' => $capturedAt,
            ])->save();

            $hold->forceFill([
                'status' => HoldStatus::CAPTURED,
                'captured_at' => $capturedAt,
            ])->save();

            $this->walletService->recalculateBalance($buyerWallet);

            $ledgerBalance = $this->walletService->getLedgerBalance($buyerWallet);
            $availableBalance = $this->walletService->getAvailableBalance($buyerWallet);

            AuditLog::query()->create([
                'user_id' => $buyer->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $buyer->id,
                'action' => 'payment.capture',
                'entity' => 'payment',
                'entity_id' => $payment->id,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'payment_reference' => $payment->reference,
                    'transaction_reference' => $transaction->reference,
                    'hold_id' => $hold->id,
                    'amount' => $amount->amount,
                    'currency' => $amount->currency->value,
                ],
            ]);

            PaymentCaptured::dispatch(
                $buyer,
                $buyerWallet->fresh() ?? $buyerWallet,
                $payment->fresh() ?? $payment,
                $hold->fresh() ?? $hold,
                $transaction,
                $amount,
            );

            return new CapturePaymentResult(
                paymentReference: (string) $payment->reference,
                transactionReference: $transaction->reference,
                paymentStatus: PaymentStatus::CAPTURED,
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

    private function resolveEscrowAccount(Currency $currency): LedgerAccount
    {
        /** @var LedgerAccount $account */
        $account = LedgerAccount::query()->firstOrCreate(
            [
                'type' => AccountType::ESCROW,
                'currency' => $currency,
                'is_system' => true,
            ],
            [
                'wallet_id' => null,
                'name' => 'Escrow',
            ],
        );

        return $account;
    }
}
