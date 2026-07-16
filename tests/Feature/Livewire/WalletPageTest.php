<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Enums\Currency;
use App\Livewire\Wallet;
use App\Services\WalletPageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class WalletPageTest extends TestCase
{
    use CreatesFinancialActors;
    use RefreshDatabase;
    use WithIdempotencyKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_wallet_page_service_returns_overview_and_paginated_entries(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 40_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 5_000,
            'currency' => 'INR',
        ])->assertOk();

        /** @var WalletPageService $service */
        $service = $this->app->make(WalletPageService::class);

        $overview = $service->overview($this->primaryUser);
        $this->assertSame(35_000, $overview->ledgerBalance);
        $this->assertSame(0, $overview->heldBalance);
        $this->assertSame(35_000, $overview->availableBalance);
        $this->assertSame(Currency::INR, $overview->currency);
        $this->assertSame('active', $overview->status->value);

        $entries = $service->entries($this->primaryUser, '', 10);
        $this->assertSame(2, $entries->total());
        $this->assertNotEmpty($entries->items());

        $depositOnly = $service->entries($this->primaryUser, 'deposit', 10);
        $this->assertSame(1, $depositOnly->total());
        $this->assertSame('deposit', $depositOnly->items()[0]->ledgerTransaction->transaction_type->value);
    }

    public function test_wallet_livewire_page_loads_balances_and_entries(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 25_000,
            'currency' => 'INR',
        ])->assertOk();

        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->assertSet('loaded', true)
            ->assertSet('ledgerBalance', 'INR 250.00')
            ->assertSet('availableBalance', 'INR 250.00')
            ->assertSet('heldBalance', 'INR 0.00')
            ->assertSet('currency', 'INR')
            ->assertSet('walletStatus', 'active')
            ->assertSee('Recent ledger entries')
            ->assertSee('INR 250.00')
            ->assertSee('Deposit')
            ->assertSee('Withdraw')
            ->assertSee('Transfer')
            ->set('search', 'deposit')
            ->assertSee('deposit');
    }

    public function test_wallet_livewire_deposit_updates_balances_and_entries(): void
    {
        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->call('openDepositModal')
            ->set('depositAmount', '15000')
            ->set('depositCurrency', 'INR')
            ->set('depositDescription', 'Demo top-up')
            ->call('deposit')
            ->assertHasNoErrors()
            ->assertSet('ledgerBalance', 'INR 150.00')
            ->assertSet('availableBalance', 'INR 150.00')
            ->assertSet('depositSuccessMessage', 'Deposit successful. Available balance: INR 150.00. Note: Demo top-up')
            ->assertSee('deposit');
    }

    public function test_wallet_livewire_deposit_validates_amount(): void
    {
        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->set('depositAmount', '')
            ->set('depositCurrency', 'INR')
            ->call('deposit')
            ->assertHasErrors(['depositAmount']);
    }

    public function test_wallet_livewire_withdraw_updates_balances_and_entries(): void
    {
        Sanctum::actingAs($this->primaryUser);
        $this->postJson('/api/wallet/deposit', [
            'amount' => 50_000,
            'currency' => 'INR',
        ])->assertOk();

        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->call('openWithdrawModal')
            ->set('withdrawAmount', '10000')
            ->set('withdrawCurrency', 'INR')
            ->set('withdrawDescription', 'Cash out')
            ->call('withdraw')
            ->assertHasNoErrors()
            ->assertSet('ledgerBalance', 'INR 400.00')
            ->assertSet('availableBalance', 'INR 400.00')
            ->assertSet('withdrawSuccessMessage', 'Withdrawal successful. Available balance: INR 400.00. Note: Cash out')
            ->assertSee('withdraw');
    }

    public function test_wallet_livewire_withdraw_rejects_insufficient_funds(): void
    {
        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->set('withdrawAmount', '1000')
            ->set('withdrawCurrency', 'INR')
            ->call('withdraw')
            ->assertHasErrors(['withdrawAmount']);
    }

    public function test_wallet_livewire_withdraw_validates_amount(): void
    {
        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->set('withdrawAmount', '')
            ->set('withdrawCurrency', 'INR')
            ->call('withdraw')
            ->assertHasErrors(['withdrawAmount']);
    }

    public function test_wallet_livewire_transfer_updates_balances_and_entries(): void
    {
        Sanctum::actingAs($this->primaryUser);
        $this->postJson('/api/wallet/deposit', [
            'amount' => 80_000,
            'currency' => 'INR',
        ])->assertOk();

        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->call('openTransferModal')
            ->call('selectTransferRecipient', $this->secondaryUser->id)
            ->set('transferAmount', '20000')
            ->set('transferCurrency', 'INR')
            ->set('transferDescription', 'Invoice share')
            ->call('transfer')
            ->assertHasNoErrors()
            ->assertSet('ledgerBalance', 'INR 600.00')
            ->assertSet('availableBalance', 'INR 600.00')
            ->assertSet('transferSuccessMessage', 'Transfer successful. Available balance: INR 600.00. Note: Invoice share')
            ->assertSee('transfer');
    }

    public function test_wallet_livewire_transfer_validates_recipient(): void
    {
        Livewire::actingAs($this->primaryUser)
            ->test(Wallet::class)
            ->call('load')
            ->set('transferAmount', '1000')
            ->set('transferCurrency', 'INR')
            ->call('transfer')
            ->assertHasErrors(['transferRecipientId']);
    }
}
