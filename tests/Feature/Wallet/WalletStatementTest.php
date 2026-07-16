<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\WalletStatus;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class WalletStatementTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $user;

    private User $otherUser;

    private Wallet $wallet;

    private Wallet $otherWallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->otherUser = User::factory()->create();

        $this->wallet = Wallet::query()->create([
            'user_id' => $this->user->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $this->otherWallet = Wallet::query()->create([
            'user_id' => $this->otherUser->id,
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

        LedgerAccount::query()->create([
            'wallet_id' => $this->otherWallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);
    }

    public function test_statement_generation(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 50_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 10_000,
            'currency' => 'INR',
        ])->assertOk();

        $response = $this->getJson($this->statementUri());

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.opening_balance', 0)
            ->assertJsonPath('data.closing_balance', 40_000)
            ->assertJsonPath('data.held_balance', 0)
            ->assertJsonPath('data.available_balance', 40_000)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'opening_balance',
                    'closing_balance',
                    'held_balance',
                    'available_balance',
                    'transactions' => [
                        '*' => [
                            'reference',
                            'type',
                            'description',
                            'amount',
                            'running_balance',
                            'created_at',
                        ],
                    ],
                    'meta' => [
                        'current_page',
                        'per_page',
                        'total',
                        'last_page',
                    ],
                ],
            ]);

        $this->assertCount(2, $response->json('data.transactions'));
    }

    public function test_opening_and_closing_balance(): void
    {
        Sanctum::actingAs($this->user);

        Carbon::setTestNow(Carbon::parse('2026-07-01 12:00:00'));

        $this->postJson('/api/wallet/deposit', [
            'amount' => 30_000,
            'currency' => 'INR',
        ])->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-07-10 12:00:00'));

        $this->postJson('/api/wallet/deposit', [
            'amount' => 20_000,
            'currency' => 'INR',
        ])->assertOk();

        $response = $this->getJson($this->statementUri(
            from: '2026-07-10',
            to: '2026-07-10',
        ));

        $response
            ->assertOk()
            ->assertJsonPath('data.opening_balance', 30_000)
            ->assertJsonPath('data.closing_balance', 50_000)
            ->assertJsonPath('data.transactions.0.amount', 20_000)
            ->assertJsonPath('data.transactions.0.running_balance', 50_000);

        Carbon::setTestNow();
    }

    public function test_running_balance_across_entries(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 100_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 25_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/deposit', [
            'amount' => 5_000,
            'currency' => 'INR',
        ])->assertOk();

        $response = $this->getJson($this->statementUri());
        $transactions = $response->json('data.transactions');

        $this->assertSame(100_000, $transactions[0]['amount']);
        $this->assertSame(100_000, $transactions[0]['running_balance']);
        $this->assertSame(-25_000, $transactions[1]['amount']);
        $this->assertSame(75_000, $transactions[1]['running_balance']);
        $this->assertSame(5_000, $transactions[2]['amount']);
        $this->assertSame(80_000, $transactions[2]['running_balance']);
        $this->assertSame(80_000, $response->json('data.closing_balance'));
    }

    public function test_held_balance_is_included(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 100_000,
            'currency' => 'INR',
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'buyer_wallet_id' => $this->wallet->id,
            'seller_wallet_id' => $this->otherWallet->id,
            'hold_id' => null,
            'amount' => 40_000,
            'fee' => 0,
            'net_amount' => 40_000,
            'currency' => Currency::INR,
            'status' => 'authorized',
            'expires_at' => now()->addHour(),
        ]);

        $hold = Hold::query()->create([
            'wallet_id' => $this->wallet->id,
            'payment_id' => $payment->id,
            'amount' => 40_000,
            'status' => HoldStatus::ACTIVE,
            'expires_at' => now()->addHour(),
        ]);

        $payment->forceFill(['hold_id' => $hold->id])->save();

        $response = $this->getJson($this->statementUri());

        $response
            ->assertOk()
            ->assertJsonPath('data.held_balance', 40_000)
            ->assertJsonPath('data.available_balance', 60_000)
            ->assertJsonPath('data.closing_balance', 100_000);
    }

    public function test_pagination(): void
    {
        Sanctum::actingAs($this->user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/wallet/deposit', [
                'amount' => 1_000,
                'currency' => 'INR',
            ])->assertOk();
        }

        $page1 = $this->getJson($this->statementUri(perPage: 2, page: 1));
        $page1
            ->assertOk()
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.per_page', 2)
            ->assertJsonPath('data.meta.total', 5)
            ->assertJsonPath('data.meta.last_page', 3)
            ->assertJsonPath('data.closing_balance', 5_000);

        $this->assertCount(2, $page1->json('data.transactions'));
        $this->assertSame(1_000, $page1->json('data.transactions.0.running_balance'));
        $this->assertSame(2_000, $page1->json('data.transactions.1.running_balance'));

        $page2 = $this->getJson($this->statementUri(perPage: 2, page: 2));
        $page2
            ->assertOk()
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.closing_balance', 5_000);

        $this->assertCount(2, $page2->json('data.transactions'));
        $this->assertSame(3_000, $page2->json('data.transactions.0.running_balance'));
        $this->assertSame(4_000, $page2->json('data.transactions.1.running_balance'));
    }

    public function test_access_control(): void
    {
        $this->getJson($this->statementUri())->assertUnauthorized();

        Sanctum::actingAs($this->user);

        $this->getJson($this->statementUri().'&wallet_id='.$this->otherWallet->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['wallet_id'], 'errors');

        Sanctum::actingAs($this->otherUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 7_500,
            'currency' => 'INR',
        ])->assertOk();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertOk();

        $response = $this->getJson($this->statementUri());
        $response
            ->assertOk()
            ->assertJsonPath('data.closing_balance', 1_000);

        $this->assertCount(1, $response->json('data.transactions'));
    }

    public function test_empty_statement(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->getJson($this->statementUri(
            from: '2026-01-01',
            to: '2026-01-31',
        ));

        $response
            ->assertOk()
            ->assertJsonPath('data.opening_balance', 0)
            ->assertJsonPath('data.closing_balance', 0)
            ->assertJsonPath('data.held_balance', 0)
            ->assertJsonPath('data.available_balance', 0)
            ->assertJsonPath('data.meta.total', 0)
            ->assertJsonPath('data.transactions', []);
    }

    private function statementUri(
        ?string $from = null,
        ?string $to = null,
        int $perPage = 15,
        int $page = 1,
    ): string {
        $from ??= now()->toDateString();
        $to ??= now()->toDateString();

        return sprintf(
            '/api/wallet/statement?from=%s&to=%s&per_page=%d&page=%d',
            $from,
            $to,
            $perPage,
            $page,
        );
    }
}
