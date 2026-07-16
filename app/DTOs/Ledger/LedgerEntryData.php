<?php

declare(strict_types=1);

namespace App\DTOs\Ledger;

use App\Enums\EntryType;
use App\ValueObjects\Money;

final readonly class LedgerEntryData
{
    public function __construct(
        public int $ledgerAccountId,
        public EntryType $entryType,
        public Money $money,
    ) {}
}
