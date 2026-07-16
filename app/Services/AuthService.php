<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\WalletStatus;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class AuthService
{
    private const TOKEN_NAME = 'api';

    /**
     * @param  array{name: string, email: string, password: string}  $data
     * @return array{user: User, token: string}
     */
    public function register(array $data): array
    {
        return DB::transaction(function () use ($data): array {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            $wallet = Wallet::query()->create([
                'user_id' => $user->id,
                'currency' => Currency::USD,
                'cached_balance' => 0,
                'status' => WalletStatus::ACTIVE,
            ]);

            LedgerAccount::query()->create([
                'wallet_id' => $wallet->id,
                'type' => AccountType::WALLET,
                'name' => 'Wallet',
                'currency' => Currency::USD,
                'is_system' => false,
            ]);

            $user->load('wallet');

            return [
                'user' => $user,
                'token' => $user->createToken(self::TOKEN_NAME)->plainTextToken,
            ];
        });
    }

    /**
     * @param  array{email: string, password: string}  $credentials
     * @return array{user: User, token: string}
     *
     * @throws AuthenticationException
     */
    public function login(array $credentials): array
    {
        $user = User::query()->where('email', $credentials['email'])->first();

        if ($user === null || ! Hash::check($credentials['password'], $user->password)) {
            throw new AuthenticationException('Invalid credentials.');
        }

        $user->load('wallet');

        return [
            'user' => $user,
            'token' => $user->createToken(self::TOKEN_NAME)->plainTextToken,
        ];
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()->delete();
    }
}
