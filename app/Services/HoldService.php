<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\AuthorizePaymentResult;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Events\HoldAuthorized;
use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\InsufficientFundsException;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class HoldService
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    /**
     * Authorize a payment by placing an ACTIVE hold.
     * Does not create ledger entries or move money.
     */
    public function authorize(
        User $buyer,
        AuthorizePaymentDTO $dto,
        AuditContext $auditContext,
        int $expiresInMinutes = 30,
    ): AuthorizePaymentResult {
        if ($expiresInMinutes < 1) {
            throw new InvalidArgumentException('expires_in_minutes must be at least 1.');
        }

        return DB::transaction(function () use ($buyer, $dto, $auditContext, $expiresInMinutes): AuthorizePaymentResult {
            if (! $dto->money->isPositive()) {
                throw new RuntimeException('Authorization amount must be greater than zero.');
            }

            $buyerWallet = Wallet::query()
                ->whereKey($dto->buyerWalletId)
                ->where('user_id', $buyer->id)
                ->firstOrFail();

            $sellerWallet = Wallet::query()
                ->whereKey($dto->sellerWalletId)
                ->firstOrFail();

            if ($buyerWallet->user_id === $sellerWallet->user_id) {
                throw new InvalidArgumentException('Cannot authorize payment to yourself.');
            }

            [$buyerWallet, $sellerWallet] = $this->lockWalletsAscending($buyerWallet, $sellerWallet);

            if ($buyerWallet->currency !== $sellerWallet->currency) {
                throw new CurrencyMismatchException(
                    sprintf(
                        'Wallet currency mismatch: buyer=%s seller=%s.',
                        $buyerWallet->currency->value,
                        $sellerWallet->currency->value,
                    ),
                );
            }

            if ($buyerWallet->currency !== $dto->money->currency) {
                throw new CurrencyMismatchException(
                    sprintf(
                        'Currency mismatch: wallet=%s request=%s.',
                        $buyerWallet->currency->value,
                        $dto->money->currency->value,
                    ),
                );
            }

            $availableBalance = $this->walletService->getAvailableBalance($buyerWallet);

            if ($availableBalance->isLessThan($dto->money)) {
                throw new InsufficientFundsException(
                    sprintf(
                        'Insufficient available balance: available=%d requested=%d.',
                        $availableBalance->amount,
                        $dto->money->amount,
                    ),
                );
            }

            $feeAmount = $dto->fee->amount;
            $netAmount = $dto->money->amount - $feeAmount;

            if ($netAmount < 0) {
                throw new InvalidArgumentException('Fee cannot exceed payment amount.');
            }

            $expiresAt = now()->addMinutes($expiresInMinutes);

            /** @var Payment $payment */
            $payment = Payment::query()->create([
                'reference' => (string) Str::uuid(),
                'buyer_wallet_id' => $buyerWallet->id,
                'seller_wallet_id' => $sellerWallet->id,
                'hold_id' => null,
                'amount' => $dto->money->amount,
                'fee' => $feeAmount,
                'net_amount' => $netAmount,
                'currency' => $dto->money->currency,
                'status' => PaymentStatus::AUTHORIZED,
                'expires_at' => $expiresAt,
            ]);

            /** @var Hold $hold */
            $hold = Hold::query()->create([
                'wallet_id' => $buyerWallet->id,
                'payment_id' => $payment->id,
                'amount' => $dto->money->amount,
                'status' => HoldStatus::ACTIVE,
                'expires_at' => $expiresAt,
            ]);

            $payment->forceFill([
                'hold_id' => $hold->id,
            ])->save();

            $ledgerBalance = $this->walletService->getLedgerBalance($buyerWallet);
            $heldBalance = $this->walletService->getHeldBalance($buyerWallet);
            $availableBalance = $this->walletService->getAvailableBalance($buyerWallet);

            AuditLog::query()->create([
                'user_id' => $buyer->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $buyer->id,
                'action' => 'payment.authorize',
                'entity' => 'payment',
                'entity_id' => $payment->id,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'payment_reference' => $payment->reference,
                    'hold_id' => $hold->id,
                    'buyer_wallet_id' => $buyerWallet->id,
                    'seller_wallet_id' => $sellerWallet->id,
                    'amount' => $dto->money->amount,
                    'currency' => $dto->money->currency->value,
                    'expires_at' => $expiresAt->toIso8601String(),
                ],
            ]);

            HoldAuthorized::dispatch(
                $buyer,
                $buyerWallet->fresh() ?? $buyerWallet,
                $sellerWallet->fresh() ?? $sellerWallet,
                $payment->fresh() ?? $payment,
                $hold->fresh() ?? $hold,
                $dto->money,
            );

            return new AuthorizePaymentResult(
                paymentReference: (string) $payment->reference,
                holdReference: (string) $hold->id,
                ledgerBalance: $ledgerBalance,
                heldBalance: $heldBalance,
                availableBalance: $availableBalance,
            );
        });
    }

    /**
     * Lock buyer and seller wallets in ascending primary-key order.
     *
     * @return array{0: Wallet, 1: Wallet}
     */
    private function lockWalletsAscending(Wallet $buyerWallet, Wallet $sellerWallet): array
    {
        $sortedIds = [$buyerWallet->id, $sellerWallet->id];
        sort($sortedIds, SORT_NUMERIC);

        /** @var Collection<int, Wallet> $locked */
        $locked = Wallet::query()
            ->whereIn('id', $sortedIds)
            // Ascending PK order — required for deadlock-safe concurrent authorizations.
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $lockedBuyer = $locked->get($buyerWallet->id);
        $lockedSeller = $locked->get($sellerWallet->id);

        if ($lockedBuyer === null || $lockedSeller === null) {
            throw new RuntimeException('Failed to lock buyer and seller wallets.');
        }

        return [$lockedBuyer, $lockedSeller];
    }
}
