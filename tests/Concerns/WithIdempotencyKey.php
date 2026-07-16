<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait WithIdempotencyKey
{
    /**
     * @return array<string, string>
     */
    protected function idempotencyHeaders(?string $key = null): array
    {
        return [
            'Idempotency-Key' => $key ?? (string) Str::uuid(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public function postJson($uri, array $data = [], array $headers = [], $options = 0): TestResponse
    {
        if (
            is_string($uri)
            && (
                str_starts_with($uri, '/api/wallet/')
                || str_starts_with($uri, '/api/payments/')
                || str_starts_with($uri, '/api/ledger/')
            )
        ) {
            $headers = array_merge($this->idempotencyHeaders(), $headers);
        }

        return parent::postJson($uri, $data, $headers, $options);
    }
}
