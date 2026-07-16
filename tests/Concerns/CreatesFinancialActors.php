<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\WalletStatus;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;

trait CreatesFinancialActors
{
    private User $primaryUser;

    private User $secondaryUser;

    private Wallet $primaryWallet;

    private Wallet $secondaryWallet;

    protected function setUpFinancialActors(Currency $currency = Currency::INR): void
    {
        $this->primaryUser = User::factory()->create();
        $this->secondaryUser = User::factory()->create();

        $this->primaryWallet = $this->createWalletFor($this->primaryUser, $currency);
        $this->secondaryWallet = $this->createWalletFor($this->secondaryUser, $currency);
    }

    protected function createWalletFor(User $user, Currency $currency = Currency::INR): Wallet
    {
        /** @var Wallet $wallet */
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => $currency,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        LedgerAccount::query()->create([
            'wallet_id' => $wallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => $currency,
            'is_system' => false,
        ]);

        return $wallet;
    }
}
