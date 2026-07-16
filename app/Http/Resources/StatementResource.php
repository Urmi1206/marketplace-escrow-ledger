<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\StatementLineDTO;
use App\DTOs\StatementResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StatementResult
 */
final class StatementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var StatementResult $result */
        $result = $this->resource;

        return [
            'opening_balance' => $result->openingBalance,
            'closing_balance' => $result->closingBalance,
            'held_balance' => $result->heldBalance,
            'available_balance' => $result->availableBalance,
            'transactions' => array_map(
                static fn (StatementLineDTO $line): array => [
                    'reference' => $line->reference,
                    'type' => $line->type,
                    'description' => $line->description,
                    'amount' => $line->amount,
                    'running_balance' => $line->runningBalance,
                    'created_at' => $line->createdAt->toIso8601String(),
                ],
                $result->transactions,
            ),
            'meta' => $result->pagination,
        ];
    }
}
