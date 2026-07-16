<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\WalletStatus;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => 'Password1!',
            'password_confirmation' => 'Password1!',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Registration successful.')
            ->assertJsonPath('data.user.email', 'jane@example.com')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => [
                        'id',
                        'name',
                        'email',
                        'wallet' => [
                            'id',
                            'currency',
                            'cached_balance',
                            'status',
                        ],
                    ],
                    'token',
                ],
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'jane@example.com',
            'name' => 'Jane Doe',
        ]);

        $user = User::query()->where('email', 'jane@example.com')->first();
        $this->assertNotNull($user);

        $wallet = Wallet::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($wallet);
        $this->assertSame(Currency::USD, $wallet->currency);
        $this->assertSame(WalletStatus::ACTIVE, $wallet->status);
        $this->assertSame(0, $wallet->cached_balance);

        $ledgerAccount = LedgerAccount::query()->where('wallet_id', $wallet->id)->first();
        $this->assertNotNull($ledgerAccount);
        $this->assertSame(AccountType::WALLET, $ledgerAccount->type);
        $this->assertFalse($ledgerAccount->is_system);
    }

    public function test_user_can_login_successfully(): void
    {
        $user = User::factory()->create([
            'email' => 'jane@example.com',
            'password' => 'Password1!',
        ]);

        Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => Currency::USD,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'jane@example.com',
            'password' => 'Password1!',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Login successful.')
            ->assertJsonPath('data.user.email', 'jane@example.com')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user',
                    'token',
                ],
            ]);
    }

    public function test_login_fails_with_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'jane@example.com',
            'password' => 'Password1!',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'jane@example.com',
            'password' => 'wrong-password',
        ]);

        $response
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Invalid credentials.');
    }

    public function test_user_can_logout(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/logout');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Logged out successfully.');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unauthenticated_access_to_me_is_rejected(): void
    {
        $response = $this->getJson('/api/me');

        $response
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_authenticated_user_can_retrieve_profile(): void
    {
        $user = User::factory()->create([
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
        ]);

        Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => Currency::USD,
            'cached_balance' => 1500,
            'status' => WalletStatus::ACTIVE,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/me');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email', 'jane@example.com')
            ->assertJsonPath('data.wallet.cached_balance', 1500)
            ->assertJsonPath('data.wallet.currency', 'USD')
            ->assertJsonPath('data.wallet.status', 'active');
    }
}
