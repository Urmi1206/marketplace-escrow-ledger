<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Collects FOR UPDATE SQL statements for lock-ordering assertions.
 */
final class LockQueryCollector
{
    /** @var list<string> */
    private array $queries = [];

    private mixed $listener = null;

    public function start(): void
    {
        $this->queries = [];

        $this->listener = function (QueryExecuted $query): void {
            $sql = strtolower($query->sql);

            if (str_contains($sql, 'for update')) {
                $this->queries[] = $query->sql;
            }
        };

        DB::listen($this->listener);
    }

    /**
     * @return list<string>
     */
    public function queries(): array
    {
        return $this->queries;
    }

    /**
     * @return list<string>
     */
    public function matching(string $tableFragment): array
    {
        $matched = [];

        foreach ($this->queries as $sql) {
            if (str_contains(strtolower($sql), strtolower($tableFragment))) {
                $matched[] = $sql;
            }
        }

        return $matched;
    }
}
