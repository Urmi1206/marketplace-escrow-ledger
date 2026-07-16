<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\CapturePaymentResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CapturePaymentResult
 */
final class CapturePaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CapturePaymentResult $result */
        $result = $this->resource;

        return [
            'payment_reference' => $result->paymentReference,
            'transaction_reference' => $result->transactionReference,
            'payment_status' => $result->paymentStatus->value,
            'ledger_balance' => $result->ledgerBalance->amount,
            'available_balance' => $result->availableBalance->amount,
        ];
    }
}
