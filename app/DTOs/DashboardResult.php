<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\Currency;

final readonly class DashboardResult
{
    /**
     * @param  list<DashboardActivityItem>  $recentActivity
     */
    public function __construct(
        public Currency $currency,
        public int $walletBalance,
        public int $heldBalance,
        public int $availableBalance,
        public int $totalDeposits,
        public int $totalWithdrawals,
        public int $totalTransfers,
        public int $pendingHolds,
        public int $capturedPayments,
        public int $releasedPayments,
        public array $recentActivity,
    ) {}
}
