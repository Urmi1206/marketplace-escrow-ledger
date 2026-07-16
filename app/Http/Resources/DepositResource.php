<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\DepositResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DepositResult
 */
final class DepositResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DepositResult $result */
        $result = $this->resource;

        return [
            'transaction_reference' => $result->transactionReference,
            'ledger_balance' => $result->ledgerBalance->amount,
            'available_balance' => $result->availableBalance->amount,
        ];
    }
}
