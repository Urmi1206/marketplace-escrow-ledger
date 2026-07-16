<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\ExpireHoldsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ExpireHoldJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $holdId,
    ) {}

    public function handle(ExpireHoldsService $expireHoldsService): void
    {
        $expireHoldsService->expireHold($this->holdId);
    }
}
