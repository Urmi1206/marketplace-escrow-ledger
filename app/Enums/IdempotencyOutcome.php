<?php

declare(strict_types=1);

namespace App\Enums;

enum IdempotencyOutcome: string
{
    case Proceed = 'proceed';
    case Replay = 'replay';
    case Conflict = 'conflict';
}
