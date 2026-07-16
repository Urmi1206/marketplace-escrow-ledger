<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\AuditContext;
use App\DTOs\ExpireHoldResult;
use App\DTOs\ExpireHoldsResult;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Events\PaymentExpired;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExpireHoldsService
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    /**
     * Expire all ACTIVE holds whose expires_at is due.
     * Processes holds in ascending PK order; each hold runs in its own transaction.
     */
    public function expireDueHolds(?AuditContext $auditContext = null): ExpireHoldsResult
    {
        $auditContext ??= $this->systemAuditContext();

        $expiredHolds = 0;
        $expiredPayments = 0;

        foreach ($this->findDueHoldIds() as $holdId) {
            $result = $this->expireHold($holdId, $auditContext);

            if ($result->holdExpired) {
                $expiredHolds++;
            }

            if ($result->paymentExpired) {
                $expiredPayments++;
            }
        }

        return new ExpireHoldsResult(
            expiredHolds: $expiredHolds,
            expiredPayments: $expiredPayments,
        );
    }

    /**
     * Expire a single hold if still ACTIVE and past expires_at.
     * Skips already-processed holds safely under lockForUpdate().
     */
    public function expireHold(int $holdId, ?AuditContext $auditContext = null): ExpireHoldResult
    {
        $auditContext ??= $this->systemAuditContext();

        return DB::transaction(function () use ($holdId, $auditContext): ExpireHoldResult {
            /** @var Hold|null $hold */
            $hold = Hold::query()
                ->whereKey($holdId)
                ->lockForUpdate()
                ->first();

            if ($hold === null) {
                return ExpireHoldResult::skipped();
            }

            if ($hold->status !== HoldStatus::ACTIVE) {
                return ExpireHoldResult::skipped();
            }

            if ($hold->expires_at === null || $hold->expires_at->isFuture()) {
                return ExpireHoldResult::skipped();
            }

            /** @var Payment|null $payment */
            $payment = Payment::query()
                ->whereKey($hold->payment_id)
                ->lockForUpdate()
                ->first();

            /** @var Wallet $buyerWallet */
            $buyerWallet = Wallet::query()
                ->whereKey($hold->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            $hold->forceFill([
                'status' => HoldStatus::EXPIRED,
            ])->save();

            $paymentExpired = false;

            if (
                $payment !== null
                && $payment->status === PaymentStatus::AUTHORIZED
                && $payment->hold_id === $hold->id
            ) {
                $payment->forceFill([
                    'status' => PaymentStatus::EXPIRED,
                ])->save();
                $paymentExpired = true;
            }

            if ($payment !== null) {
                $amount = new Money($payment->amount, $payment->currency);
                $entityId = $payment->id;
                $paymentReference = $payment->reference;
            } else {
                $amount = new Money($hold->amount, $buyerWallet->currency);
                $entityId = $hold->payment_id;
                $paymentReference = null;
            }

            $heldBalance = $this->walletService->getHeldBalance($buyerWallet);
            $availableBalance = $this->walletService->getAvailableBalance($buyerWallet);

            /** @var User $buyer */
            $buyer = User::query()->findOrFail($buyerWallet->user_id);

            AuditLog::query()->create([
                'user_id' => $buyer->id,
                'request_id' => $auditContext->requestId,
                'trace_id' => $auditContext->traceId,
                'actor_id' => $buyer->id,
                'action' => 'payment.expire',
                'entity' => 'payment',
                'entity_id' => $entityId,
                'ip_address' => $auditContext->ipAddress,
                'user_agent' => $auditContext->userAgent,
                'metadata' => [
                    'payment_reference' => $paymentReference,
                    'hold_id' => $hold->id,
                    'amount' => $amount->amount,
                    'currency' => $amount->currency->value,
                    'hold_expired' => true,
                    'payment_expired' => $paymentExpired,
                    'held_balance' => $heldBalance->amount,
                    'available_balance' => $availableBalance->amount,
                ],
            ]);

            if ($payment !== null && $paymentExpired) {
                PaymentExpired::dispatch(
                    $buyer,
                    $buyerWallet->fresh() ?? $buyerWallet,
                    $payment->fresh() ?? $payment,
                    $hold->fresh() ?? $hold,
                    $amount,
                    $heldBalance,
                    $availableBalance,
                );
            }

            return new ExpireHoldResult(
                holdExpired: true,
                paymentExpired: $paymentExpired,
            );
        });
    }

    /**
     * @return list<int>
     */
    public function findDueHoldIds(): array
    {
        $holdIds = [];

        $holds = Hold::query()
            ->where('status', HoldStatus::ACTIVE)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->get(['id']);

        foreach ($holds as $hold) {
            $holdIds[] = $hold->id;
        }

        return $holdIds;
    }

    private function systemAuditContext(): AuditContext
    {
        return new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: null,
            userAgent: 'payments:expire-holds',
        );
    }
}
