<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletStatus;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

/**
 * Invalid payment state transitions not covered by per-action happy/negative suites.
 */
final class PaymentInvalidStateMatrixTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $buyer;

    private User $seller;

    private Wallet $buyerWallet;

    private Wallet $sellerWallet;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.platform_fee_percent' => 5]);

        $this->buyer = User::factory()->create();
        $this->seller = User::factory()->create();

        $this->buyerWallet = $this->createWallet($this->buyer);
        $this->sellerWallet = $this->createWallet($this->seller);
    }

    public function test_cannot_refund_authorized_payment(): void
    {
        $payment = $this->authorizePayment(50_000);

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 10_000,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_cannot_refund_released_payment(): void
    {
        $payment = $this->capturePayment(70_000);

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/release')->assertOk();

        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 10_000,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_cannot_release_refunded_payment(): void
    {
        $payment = $this->capturePayment(60_000);

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/refund', [
            'amount' => 60_000,
        ])->assertOk();

        $this->postJson('/api/payments/'.$payment->id.'/release')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_cannot_capture_voided_payment(): void
    {
        $payment = $this->authorizePayment(40_000);

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/void')->assertOk();

        $this->postJson('/api/payments/'.$payment->id.'/capture')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_cannot_void_expired_payment(): void
    {
        $payment = $this->authorizePayment(45_000);

        Hold::query()->whereKey($payment->hold_id)->update([
            'status' => HoldStatus::EXPIRED->value,
            'expires_at' => now()->subMinute(),
        ]);

        $payment->forceFill([
            'status' => PaymentStatus::EXPIRED,
            'expires_at' => now()->subMinute(),
        ])->save();

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/void')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    private function authorizePayment(int $amount): Payment
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => $amount,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        return $payment;
    }

    private function capturePayment(int $amount): Payment
    {
        $payment = $this->authorizePayment($amount);

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        return $payment->fresh() ?? $payment;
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
