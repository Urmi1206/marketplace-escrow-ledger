<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * Immutable reconciliation report with counts and findings.
 */
final readonly class ReconciliationReport
{
    /**
     * @param  list<string>  $discrepancies
     * @param  list<string>  $warnings
     * @param  array<string, bool>  $checks
     */
    public function __construct(
        public int $accountsChecked,
        public int $walletsChecked,
        public int $paymentsChecked,
        public int $holdsChecked,
        public int $transactionsChecked,
        public array $discrepancies,
        public array $warnings,
        public array $checks,
        public string $generatedAt,
        public ?string $reportPath = null,
    ) {}

    public function discrepancyCount(): int
    {
        return count($this->discrepancies);
    }

    public function warningCount(): int
    {
        return count($this->warnings);
    }

    public function isClean(): bool
    {
        return $this->discrepancies === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'generated_at' => $this->generatedAt,
            'accounts_checked' => $this->accountsChecked,
            'wallets_checked' => $this->walletsChecked,
            'payments_checked' => $this->paymentsChecked,
            'holds_checked' => $this->holdsChecked,
            'transactions_checked' => $this->transactionsChecked,
            'discrepancies_found' => $this->discrepancyCount(),
            'warnings' => $this->warnings,
            'discrepancies' => $this->discrepancies,
            'checks' => $this->checks,
            'report_path' => $this->reportPath,
        ];
    }
}
