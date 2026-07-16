<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Runs multiple callables and captures successes vs thrown exceptions.
 * Used to simulate competing operations under lockForUpdate() isolation.
 *
 * @phpstan-type Outcome array{success: bool, result: mixed, exception: \Throwable|null}
 */
final class ConcurrentAttemptRunner
{
    /**
     * @param  list<callable(): mixed>  $operations
     * @return list<Outcome>
     */
    public static function run(array $operations): array
    {
        $outcomes = [];

        foreach ($operations as $operation) {
            try {
                $outcomes[] = [
                    'success' => true,
                    'result' => $operation(),
                    'exception' => null,
                ];
            } catch (\Throwable $exception) {
                $outcomes[] = [
                    'success' => false,
                    'result' => null,
                    'exception' => $exception,
                ];
            }
        }

        return $outcomes;
    }

    /**
     * @param  list<Outcome>  $outcomes
     */
    public static function successCount(array $outcomes): int
    {
        $count = 0;

        foreach ($outcomes as $outcome) {
            if ($outcome['success']) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<Outcome>  $outcomes
     * @return list<\Throwable>
     */
    public static function exceptions(array $outcomes): array
    {
        $exceptions = [];

        foreach ($outcomes as $outcome) {
            if ($outcome['exception'] instanceof \Throwable) {
                $exceptions[] = $outcome['exception'];
            }
        }

        return $exceptions;
    }
}
