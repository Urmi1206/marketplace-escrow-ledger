<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\VoidAuthorizationDTO;
use App\DTOs\VoidAuthorizationResult;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Events\PaymentVoided;
use App\Exceptions\InvalidPaymentStateException;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;

final class VoidAuthorizationService
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    /**
     * Void an authorized payment: release the ACTIVE hold without ledger movement.
     */
    public function void(
        User $buyer,
        VoidAuthorizationDTO $dto,
        AuditContext $auditContext,
    ): VoidAuthorizationResult {
        return DB::transaction(function () use ($buyer, $dto, $auditContext): VoidAuthorizationResult {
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

            /** @var Wallet $buyerWallet */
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
                        'Only AUTHORIZED payments can be voided. Current status: %s.',
                        $payment->status->value,
                    ),
                );
            }

            if ($hold->status !== HoldStatus::ACTIVE) {
                throw new InvalidPaymentStateException(
                    sprintf(
                        'Hold must be ACTIVE to void. Current status: %s.',
                        $hold->status->value,
                    ),
                );
            }

            $amount = new Money($payment->amount, $payment->currency);
            $voidedAt = now();

            $payment->forceFill([
                'status' => PaymentStatus::VOIDED,
                'voided_at' => $voidedAt,
            ])->save();

            $hold->forceFill([
                'status' => HoldStatus::VOIDED,
                'voided_at' => $voidedAt,
            ])->save();

            $heldBalance = $this->walletService->getHeldBalance($buyerWallet);
            $availableBalance = $this->walletService->getAvailableBalance($buyerWallet);

            AuditLog::query()->create([
                'user_id' => $buyer->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $buyer->id,
                'action' => 'payment.void',
                'entity' => 'payment',
                'entity_id' => $payment->id,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'payment_reference' => $payment->reference,
                    'hold_id' => $hold->id,
                    'amount' => $amount->amount,
                    'currency' => $amount->currency->value,
                    'held_balance' => $heldBalance->amount,
                    'available_balance' => $availableBalance->amount,
                ],
            ]);

            PaymentVoided::dispatch(
                $buyer,
                $buyerWallet->fresh() ?? $buyerWallet,
                $payment->fresh() ?? $payment,
                $hold->fresh() ?? $hold,
                $amount,
                $heldBalance,
                $availableBalance,
            );

            return new VoidAuthorizationResult(
                paymentReference: (string) $payment->reference,
                paymentStatus: PaymentStatus::VOIDED,
                heldBalance: $heldBalance,
                availableBalance: $availableBalance,
            );
        });
    }
}
