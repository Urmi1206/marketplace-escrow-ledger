<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ExpireHoldsService;
use Illuminate\Console\Command;

final class ExpireHoldsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'payments:expire-holds';

    /**
     * @var string
     */
    protected $description = 'Expire ACTIVE payment holds that have passed their expires_at timestamp';

    public function handle(ExpireHoldsService $expireHoldsService): int
    {
        $result = $expireHoldsService->expireDueHolds();

        $this->info(sprintf('Expired Holds: %d', $result->expiredHolds));
        $this->info(sprintf('Expired Payments: %d', $result->expiredPayments));

        return self::SUCCESS;
    }
}
