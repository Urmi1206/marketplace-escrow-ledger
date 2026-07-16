<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * Outcome of a ledger reconciliation run.
 */
final readonly class ReconciliationResult
{
    public function __construct(
        public ReconciliationReport $report,
        public bool $passed,
    ) {}
}
