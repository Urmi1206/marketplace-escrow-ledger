<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduler;

use App\Console\Commands\ExpireHoldsCommand;
use App\Console\Commands\LedgerReconciliationCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ensures both financial scheduled jobs are registered with expected cadence.
 */
final class FinancialSchedulerTest extends TestCase
{
    use RefreshDatabase;

    public function test_financial_schedules_are_registered(): void
    {
        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        $expireMatched = false;
        $reconcileMatched = false;

        foreach ($schedule->events() as $event) {
            $command = $event->command ?? '';

            if (
                str_contains($command, 'payments:expire-holds')
                || str_contains($command, ExpireHoldsCommand::class)
            ) {
                $this->assertSame('* * * * *', $event->expression);
                $expireMatched = true;
            }

            if (
                str_contains($command, 'ledger:reconcile')
                || str_contains($command, LedgerReconciliationCommand::class)
            ) {
                $this->assertSame('0 0 * * *', $event->expression);
                $reconcileMatched = true;
            }
        }

        $this->assertTrue($expireMatched, 'payments:expire-holds is not scheduled every minute.');
        $this->assertTrue($reconcileMatched, 'ledger:reconcile is not scheduled daily.');
    }
}
