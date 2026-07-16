<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\AuthorizePaymentResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuthorizePaymentResult
 */
final class AuthorizePaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AuthorizePaymentResult $result */
        $result = $this->resource;

        return [
            'payment_reference' => $result->paymentReference,
            'hold_reference' => $result->holdReference,
            'ledger_balance' => $result->ledgerBalance->amount,
            'held_balance' => $result->heldBalance->amount,
            'available_balance' => $result->availableBalance->amount,
        ];
    }
}
