<?php

declare(strict_types=1);

namespace Tests\Feature\Idempotency;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\WalletStatus;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsFinancialIntegrity;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

/**
 * Idempotent replay coverage for withdraw and transfer (deposit covered elsewhere).
 */
final class WalletMutationIdempotencyTest extends TestCase
{
    use AssertsFinancialIntegrity;
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $sender;

    private User $recipient;

    private Wallet $senderWallet;

    private Wallet $recipientWallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = User::factory()->create();
        $this->recipient = User::factory()->create();

        $this->senderWallet = $this->createWallet($this->sender);
        $this->recipientWallet = $this->createWallet($this->recipient);

        Sanctum::actingAs($this->sender);
        $this->postJson('/api/wallet/deposit', [
            'amount' => 100_000,
            'currency' => 'INR',
        ])->assertOk();
    }

    public function test_withdraw_replay_returns_cached_response_without_double_debit(): void
    {
        $key = (string) Str::uuid();
        $payload = [
            'amount' => 25_000,
            'currency' => 'INR',
        ];

        $first = $this->postJson('/api/wallet/withdraw', $payload, $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson('/api/wallet/withdraw', $payload, $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.transaction_reference', $first->json('data.transaction_reference'))
            ->assertJsonPath('data.ledger_balance', $first->json('data.ledger_balance'))
            ->assertJsonPath('data.available_balance', $first->json('data.available_balance'));

        $this->assertSame(75_000, $this->senderWallet->fresh()?->cached_balance);
        $this->assertSame(2, LedgerTransaction::query()->count());
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
        $this->assertWalletBalancesConsistent($this->senderWallet->fresh() ?? $this->senderWallet);
    }

    public function test_transfer_replay_returns_cached_response_without_double_move(): void
    {
        $key = (string) Str::uuid();
        $payload = [
            'recipient_id' => $this->recipient->id,
            'amount' => 30_000,
            'currency' => 'INR',
            'description' => 'idempotent transfer',
        ];

        $first = $this->postJson('/api/wallet/transfer', $payload, $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson('/api/wallet/transfer', $payload, $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.transaction_reference', $first->json('data.transaction_reference'))
            ->assertJsonPath('data.sender_balance', $first->json('data.sender_balance'))
            ->assertJsonPath('data.recipient_balance', $first->json('data.recipient_balance'));

        $this->assertSame(70_000, $this->senderWallet->fresh()?->cached_balance);
        $this->assertSame(30_000, $this->recipientWallet->fresh()?->cached_balance);
        $this->assertSame(2, LedgerTransaction::query()->count());
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
    }

    public function test_withdraw_same_key_different_payload_returns_conflict(): void
    {
        $key = 'withdraw-conflict-key';

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 10_000,
            'currency' => 'INR',
        ], $this->idempotencyHeaders($key))->assertOk();

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 20_000,
            'currency' => 'INR',
        ], $this->idempotencyHeaders($key))
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertSame(90_000, $this->senderWallet->fresh()?->cached_balance);
    }

    private function createWallet(User $user): Wallet
    {
        /** @var Wallet $wallet */
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        LedgerAccount::query()->create([
            'wallet_id' => $wallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);

        return $wallet;
    }
}
