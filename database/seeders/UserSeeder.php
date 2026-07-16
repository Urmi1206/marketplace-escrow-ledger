<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\WalletStatus;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class UserSeeder extends Seeder
{
    /**
     * Seed demo users with wallets and ledger accounts.
     *
     * Default password for all seeded users: password
     */
    public function run(): void
    {
        $users = [
            [
                'name' => 'Admin User',
                'email' => 'admin@example.com',
                'currency' => Currency::USD,
            ],
            [
                'name' => 'Buyer User',
                'email' => 'buyer@example.com',
                'currency' => Currency::INR,
            ],
            [
                'name' => 'Seller User',
                'email' => 'seller@example.com',
                'currency' => Currency::INR,
            ],
        ];

        foreach ($users as $data) {
            $this->seedUser(
                name: $data['name'],
                email: $data['email'],
                currency: $data['currency'],
            );
        }
    }

    private function seedUser(string $name, string $email, Currency $currency): void
    {
        DB::transaction(function () use ($name, $email, $currency): void {
            /** @var User $user */
            $user = User::query()->updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make('password'),
                    'email_verified_at' => now(),
                ],
            );

            /** @var Wallet $wallet */
            $wallet = Wallet::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'currency' => $currency,
                    'cached_balance' => 0,
                    'status' => WalletStatus::ACTIVE,
                ],
            );

            LedgerAccount::query()->updateOrCreate(
                [
                    'wallet_id' => $wallet->id,
                    'type' => AccountType::WALLET,
                ],
                [
                    'name' => 'Wallet',
                    'currency' => $currency,
                    'is_system' => false,
                ],
            );
        });
    }
}
