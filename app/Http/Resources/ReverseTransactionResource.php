<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\ReverseTransactionResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReverseTransactionResult
 */
final class ReverseTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ReverseTransactionResult $result */
        $result = $this->resource;

        return [
            'original_transaction' => $result->originalTransaction,
            'reversal_transaction' => $result->reversalTransaction,
            'status' => $result->status->value,
        ];
    }
}
