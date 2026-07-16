<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * @phpstan-type StatementPagination array{
 *     current_page: int,
 *     per_page: int,
 *     total: int,
 *     last_page: int,
 *     from: int|null,
 *     to: int|null
 * }
 */
final readonly class StatementResult
{
    /**
     * @param  list<StatementLineDTO>  $transactions
     * @param  StatementPagination  $pagination
     */
    public function __construct(
        public int $openingBalance,
        public int $closingBalance,
        public int $heldBalance,
        public int $availableBalance,
        public array $transactions,
        public array $pagination,
    ) {}
}
