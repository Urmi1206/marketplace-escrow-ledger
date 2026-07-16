<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\Currency;
use App\Enums\WalletStatus;

final readonly class WalletOverviewResult
{
    public function __construct(
        public int $ledgerBalance,
        public int $heldBalance,
        public int $availableBalance,
        public Currency $currency,
        public WalletStatus $status,
    ) {}
}
