<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\TransferResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TransferResult
 */
final class TransferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TransferResult $result */
        $result = $this->resource;

        return [
            'transaction_reference' => $result->transactionReference,
            'sender_balance' => $result->senderBalance->amount,
            'recipient_balance' => $result->recipientBalance->amount,
            'available_balance' => $result->availableBalance->amount,
        ];
    }
}
