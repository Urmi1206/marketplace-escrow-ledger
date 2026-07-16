<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\RefundResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RefundResult
 */
final class RefundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var RefundResult $result */
        $result = $this->resource;

        return [
            'payment_reference' => $result->paymentReference,
            'refund_amount' => $result->refundAmount,
            'remaining_refundable' => $result->remainingRefundable,
            'payment_status' => $result->paymentStatus->value,
        ];
    }
}
