<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\VoidAuthorizationResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VoidAuthorizationResult
 */
final class VoidAuthorizationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var VoidAuthorizationResult $result */
        $result = $this->resource;

        return [
            'payment_reference' => $result->paymentReference,
            'payment_status' => $result->paymentStatus->value,
            'held_balance' => $result->heldBalance->amount,
            'available_balance' => $result->availableBalance->amount,
        ];
    }
}
