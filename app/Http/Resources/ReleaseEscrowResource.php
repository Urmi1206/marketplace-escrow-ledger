<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\ReleaseEscrowResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReleaseEscrowResult
 */
final class ReleaseEscrowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ReleaseEscrowResult $result */
        $result = $this->resource;

        return [
            'payment_reference' => $result->paymentReference,
            'seller_amount' => $result->sellerAmount,
            'platform_fee' => $result->platformFee,
            'transaction_reference' => $result->transactionReference,
            'payment_status' => $result->paymentStatus->value,
        ];
    }
}
