<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\WithdrawResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WithdrawResult
 */
final class WithdrawResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WithdrawResult $result */
        $result = $this->resource;

        return [
            'transaction_reference' => $result->transactionReference,
            'ledger_balance' => $result->ledgerBalance->amount,
            'available_balance' => $result->availableBalance->amount,
        ];
    }
}
