<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\DepositMoneyDTO;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CapturePaymentService;
use App\Services\DepositService;
use App\Services\HoldService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\Support\AuditContextFactory;
use Tests\TestCase;

/**
 * Access-control matrix for mutating wallet/payment/ledger APIs.
 */
final class ApiAccessControlTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $buyer;

    private User $seller;

    private User $stranger;

    private Wallet $buyerWallet;

    private Wallet $sellerWallet;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.platform_fee_percent' => 5]);

        $this->buyer = User::factory()->create();
        $this->seller = User::factory()->create();
        $this->stranger = User::factory()->create();

        $this->buyerWallet = $this->createWallet($this->buyer);
        $this->sellerWallet = $this->createWallet($this->seller);
        $this->createWallet($this->stranger);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $authorized = $this->seedAuthorizedPayment(40_000);
        $captured = $this->seedCapturedPayment(50_000);

        /** @var LedgerTransaction $transaction */
        $transaction = LedgerTransaction::query()
            ->where('transaction_type', TransactionType::DEPOSIT->value)
            ->latest('id')
            ->firstOrFail();

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->seller->id,
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertUnauthorized();

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertUnauthorized();

        $this->postJson('/api/payments/'.$authorized->id.'/capture')->assertUnauthorized();
        $this->postJson('/api/payments/'.$authorized->id.'/void')->assertUnauthorized();
        $this->postJson('/api/payments/'.$captured->id.'/release')->assertUnauthorized();
        $this->postJson('/api/payments/'.$captured->id.'/refund', [
            'amount' => 1_000,
        ])->assertUnauthorized();
        $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse')->assertUnauthorized();
    }

    public function test_third_party_cannot_void_refund_or_release(): void
    {
        $authorized = $this->seedAuthorizedPayment(40_000);

        Sanctum::actingAs($this->stranger);
        $this->postJson('/api/payments/'.$authorized->id.'/void')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $captured = $this->seedCapturedPayment(45_000);

        Sanctum::actingAs($this->stranger);
        $this->postJson('/api/payments/'.$captured->id.'/refund', [
            'amount' => 5_000,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->postJson('/api/payments/'.$captured->id.'/release')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_seller_cannot_void_authorization(): void
    {
        $payment = $this->seedAuthorizedPayment(35_000);

        Sanctum::actingAs($this->seller);
        $this->postJson('/api/payments/'.$payment->id.'/void')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_seller_can_release_and_refund_captured_payment(): void
    {
        $toRelease = $this->seedCapturedPayment(80_000);

        Sanctum::actingAs($this->seller);
        $this->postJson('/api/payments/'.$toRelease->id.'/release')
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'released');

        $toRefund = $this->seedCapturedPayment(60_000);

        Sanctum::actingAs($this->seller);
        $this->postJson('/api/payments/'.$toRefund->id.'/refund', [
            'amount' => 10_000,
        ])
            ->assertOk()
            ->assertJsonPath('data.refund_amount', 10_000);
    }

    public function test_seller_cannot_capture_buyer_authorization(): void
    {
        $payment = $this->seedAuthorizedPayment(55_000);

        Sanctum::actingAs($this->seller);
        $this->postJson('/api/payments/'.$payment->id.'/capture')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    private function seedAuthorizedPayment(int $amount): Payment
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);

        $depositService->deposit(
            $this->buyer,
            new DepositMoneyDTO($this->buyerWallet->id, new Money($amount, Currency::INR)),
            AuditContextFactory::make(),
        );

        $holdService->authorize(
            $this->buyer,
            new AuthorizePaymentDTO(
                buyerWalletId: $this->buyerWallet->id,
                sellerWalletId: $this->sellerWallet->id,
                money: new Money($amount, Currency::INR),
                fee: new Money(0, Currency::INR),
            ),
            AuditContextFactory::make(),
            30,
        );

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        return $payment;
    }

    private function seedCapturedPayment(int $amount): Payment
    {
        $payment = $this->seedAuthorizedPayment($amount);

        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        $captureService->capture(
            $this->buyer,
            new CapturePaymentDTO(paymentId: $payment->id),
            AuditContextFactory::make(),
        );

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
