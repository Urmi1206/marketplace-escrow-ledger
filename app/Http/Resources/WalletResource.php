<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Wallet
 */
final class WalletResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Wallet $wallet */
        $wallet = $this->resource;

        return [
            'id' => $wallet->id,
            'currency' => $wallet->currency->value,
            'cached_balance' => $wallet->cached_balance,
            'status' => $wallet->status->value,
            'created_at' => $wallet->created_at?->toIso8601String(),
            'updated_at' => $wallet->updated_at?->toIso8601String(),
        ];
    }
}
