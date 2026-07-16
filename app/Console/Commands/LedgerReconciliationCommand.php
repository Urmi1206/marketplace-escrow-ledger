<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReconciliationService;
use Illuminate\Console\Command;

final class LedgerReconciliationCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ledger:reconcile';

    /**
     * @var string
     */
    protected $description = 'Run a read-only ledger reconciliation and persist a JSON report';

    public function handle(ReconciliationService $reconciliationService): int
    {
        $result = $reconciliationService->reconcile();
        $report = $result->report;

        $this->newLine();
        $this->info('Ledger Reconciliation Report');
        $this->line(sprintf('Accounts Checked: %d', $report->accountsChecked));
        $this->line(sprintf('Wallets Checked: %d', $report->walletsChecked));
        $this->line(sprintf('Payments Checked: %d', $report->paymentsChecked));
        $this->line(sprintf('Holds Checked: %d', $report->holdsChecked));
        $this->line(sprintf('Transactions Checked: %d', $report->transactionsChecked));
        $this->line(sprintf('Discrepancies Found: %d', $report->discrepancyCount()));
        $this->line(sprintf('Warnings: %d', $report->warningCount()));

        if ($report->reportPath !== null) {
            $this->line(sprintf('Report JSON: %s', $report->reportPath));
        }

        $this->newLine();

        if ($report->checks['ledger_balanced'] ?? false) {
            $this->info('✓ Ledger Balanced');
        } else {
            $this->error('✗ Ledger Balanced');
        }

        if ($report->checks['wallet_balances_match'] ?? false) {
            $this->info('✓ Wallet Balances Match');
        } else {
            $this->error('✗ Wallet Balances Match');
        }

        if ($report->checks['holds_valid'] ?? false) {
            $this->info('✓ Holds Valid');
        } else {
            $this->error('✗ Holds Valid');
        }

        if ($report->checks['money_conserved'] ?? false) {
            $this->info('✓ Money Conserved');
        } else {
            $this->error('✗ Money Conserved');
        }

        if ($report->discrepancies !== []) {
            $this->newLine();
            $this->error('Discrepancies:');

            foreach ($report->discrepancies as $discrepancy) {
                $this->line('  - '.$discrepancy);
            }
        }

        if ($report->warnings !== []) {
            $this->newLine();
            $this->warn('Warnings:');

            foreach ($report->warnings as $warning) {
                $this->line('  - '.$warning);
            }
        }

        $this->newLine();

        return $result->passed ? self::SUCCESS : self::FAILURE;
    }
}
