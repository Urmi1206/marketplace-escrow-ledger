<?php

declare(strict_types=1);

namespace Tests\Feature\Idempotency;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\WalletStatus;
use App\Models\IdempotencyKey;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\IdempotencyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class IdempotencyTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $user;

    private Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();

        $this->wallet = Wallet::query()->create([
            'user_id' => $this->user->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        LedgerAccount::query()->create([
            'wallet_id' => $this->wallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);
    }

    public function test_new_idempotency_key_succeeds(): void
    {
        Sanctum::actingAs($this->user);

        $key = (string) Str::uuid();

        $response = $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ], $this->idempotencyHeaders($key));

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.ledger_balance', 10_000);

        $this->assertDatabaseHas('idempotency_keys', [
            'user_id' => $this->user->id,
            'key' => $key,
            'status_code' => 200,
        ]);

        $this->assertSame(10_000, $this->wallet->fresh()?->cached_balance);
    }

    public function test_replay_returns_cached_response(): void
    {
        Sanctum::actingAs($this->user);

        $key = 'replay-same-payload';
        $payload = [
            'amount' => 10_000,
            'currency' => 'INR',
        ];

        $first = $this->postJson('/api/wallet/deposit', $payload, $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson('/api/wallet/deposit', $payload, $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Deposit successful')
            ->assertJsonPath('data.transaction_reference', $first->json('data.transaction_reference'))
            ->assertJsonPath('data.ledger_balance', $first->json('data.ledger_balance'))
            ->assertJsonPath('data.available_balance', $first->json('data.available_balance'));
    }

    public function test_replay_does_not_move_money_twice(): void
    {
        Sanctum::actingAs($this->user);

        $key = 'replay-no-double-credit';
        $payload = [
            'amount' => 10_000,
            'currency' => 'INR',
        ];

        $this->postJson('/api/wallet/deposit', $payload, $this->idempotencyHeaders($key))->assertOk();
        $this->postJson('/api/wallet/deposit', $payload, $this->idempotencyHeaders($key))->assertOk();

        $this->assertSame(10_000, $this->wallet->fresh()?->cached_balance);
        $this->assertSame(1, LedgerTransaction::query()->count());
        $this->assertSame(1, IdempotencyKey::query()->where('key', $key)->count());
    }

    public function test_same_key_different_payload_returns_conflict(): void
    {
        Sanctum::actingAs($this->user);

        $key = 'conflict-different-payload';

        $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ], $this->idempotencyHeaders($key))->assertOk();

        $response = $this->postJson('/api/wallet/deposit', [
            'amount' => 20_000,
            'currency' => 'INR',
        ], $this->idempotencyHeaders($key));

        $response
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Idempotency key already used with different request.');

        $this->assertSame(10_000, $this->wallet->fresh()?->cached_balance);
        $this->assertSame(1, LedgerTransaction::query()->count());
    }

    public function test_expired_key_processes_again(): void
    {
        Sanctum::actingAs($this->user);

        $key = 'expired-key-reuse';

        $this->postJson('/api/wallet/deposit', [
            'amount' => 5_000,
            'currency' => 'INR',
        ], $this->idempotencyHeaders($key))->assertOk();

        IdempotencyKey::query()
            ->where('user_id', $this->user->id)
            ->where('key', $key)
            ->update([
                'expires_at' => Carbon::now()->subHour(),
            ]);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 5_000,
            'currency' => 'INR',
        ], $this->idempotencyHeaders($key))->assertOk();

        $this->assertSame(10_000, $this->wallet->fresh()?->cached_balance);
        $this->assertSame(2, LedgerTransaction::query()->count());
    }

    public function test_concurrent_duplicate_requests_only_execute_once(): void
    {
        Sanctum::actingAs($this->user);

        $key = 'concurrent-key';
        $payload = [
            'amount' => 7_500,
            'currency' => 'INR',
        ];

        $request = Request::create('/api/wallet/deposit', 'POST', $payload);
        $request->headers->set('Idempotency-Key', $key);
        $request->setUserResolver(fn (): User => $this->user);

        /** @var IdempotencyService $service */
        $service = $this->app->make(IdempotencyService::class);
        $hash = $service->hashRequest($request, $this->user);

        $first = $service->begin($this->user->id, $key, $hash);
        $second = $service->begin($this->user->id, $key, $hash);

        $this->assertTrue($first->shouldProceed());
        $this->assertTrue($second->isConflict());
        $this->assertSame(
            'Idempotency request is already in progress.',
            $second->message,
        );

        $service->complete($this->user->id, $key, 200, [
            'success' => true,
            'message' => 'cached',
            'data' => ['ok' => true],
        ]);

        $third = $service->begin($this->user->id, $key, $hash);
        $this->assertTrue($third->isReplay());
        $this->assertSame(200, $third->statusCode);
    }

    public function test_missing_idempotency_key_is_rejected(): void
    {
        Sanctum::actingAs($this->user);

        $response = parent::postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The Idempotency-Key header is required.');
    }
}
