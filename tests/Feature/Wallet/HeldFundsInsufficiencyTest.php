<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\WalletStatus;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AssertsFinancialIntegrity;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

/**
 * Covers insufficient available funds when ledger balance is locked by ACTIVE holds.
 */
final class HeldFundsInsufficiencyTest extends TestCase
{
    use AssertsFinancialIntegrity;
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $buyer;

    private User $seller;

    private User $recipient;

    private Wallet $buyerWallet;

    private Wallet $sellerWallet;

    private Wallet $recipientWallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->create();
        $this->seller = User::factory()->create();
        $this->recipient = User::factory()->create();

        $this->buyerWallet = $this->createWallet($this->buyer);
        $this->sellerWallet = $this->createWallet($this->seller);
        $this->recipientWallet = $this->createWallet($this->recipient);
    }

    public function test_withdraw_is_rejected_when_funds_are_held(): void
    {
        $this->fundAndAuthorize(100_000, 60_000);

        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/wallet/withdraw', [
            'amount' => 50_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->buyerWallet->refresh();
        $this->assertSame(100_000, $this->buyerWallet->cached_balance);
        $this->assertWalletBalancesConsistent($this->buyerWallet);
        $this->assertHeldBalanceMatchesActiveHolds($this->buyerWallet);
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
    }

    public function test_transfer_is_rejected_when_funds_are_held(): void
    {
        $this->fundAndAuthorize(100_000, 70_000);

        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 40_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->assertSame(100_000, $this->buyerWallet->fresh()?->cached_balance);
        $this->assertSame(0, $this->recipientWallet->fresh()?->cached_balance);
        $this->assertWalletBalancesConsistent($this->buyerWallet->fresh() ?? $this->buyerWallet);
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
    }

    public function test_withdraw_exact_residual_available_after_hold_succeeds(): void
    {
        $this->fundAndAuthorize(100_000, 60_000);

        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 40_000,
            'currency' => 'INR',
        ])
            ->assertOk()
            ->assertJsonPath('data.ledger_balance', 60_000)
            ->assertJsonPath('data.available_balance', 0);

        $this->assertWalletBalancesConsistent($this->buyerWallet->fresh() ?? $this->buyerWallet);
        $this->assertHeldBalanceMatchesActiveHolds($this->buyerWallet->fresh() ?? $this->buyerWallet);
        $this->assertLedgerDebitsEqualCredits();
        $this->assertMoneyConserved(Currency::INR);
    }

    private function fundAndAuthorize(int $depositAmount, int $holdAmount): void
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $depositAmount,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => $holdAmount,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();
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
