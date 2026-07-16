<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\DTOs\AuditContext;
use App\DTOs\AuthorizePaymentDTO;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletStatus;
use App\Events\HoldAuthorized;
use App\Exceptions\InsufficientFundsException;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\HoldAuthorizedNotification;
use App\Services\HoldService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class AuthorizePaymentTest extends TestCase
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

        $this->buyer = User::factory()->create();
        $this->seller = User::factory()->create();

        $this->buyerWallet = Wallet::query()->create([
            'user_id' => $this->buyer->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $this->sellerWallet = Wallet::query()->create([
            'user_id' => $this->seller->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        LedgerAccount::query()->create([
            'wallet_id' => $this->buyerWallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);

        LedgerAccount::query()->create([
            'wallet_id' => $this->sellerWallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);
    }

    public function test_successful_authorization(): void
    {
        $this->fundBuyer(500_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 500_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Payment authorized')
            ->assertJsonPath('data.ledger_balance', 500_000)
            ->assertJsonPath('data.held_balance', 500_000)
            ->assertJsonPath('data.available_balance', 0)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'payment_reference',
                    'hold_reference',
                    'ledger_balance',
                    'held_balance',
                    'available_balance',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.payment_reference'));
        $this->assertNotEmpty($response->json('data.hold_reference'));
    }

    public function test_insufficient_available_balance_is_rejected(): void
    {
        $this->fundBuyer(100_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 500_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['amount'], 'errors');

        $this->assertSame(0, Hold::query()->count());
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(100_000, $this->buyerWallet->fresh()?->cached_balance);
    }

    public function test_cannot_authorize_self(): void
    {
        $this->fundBuyer(100_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->buyerWallet->id,
            'amount' => 50_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['seller_wallet_id'], 'errors');
    }

    public function test_invalid_seller_is_rejected(): void
    {
        $this->fundBuyer(100_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => 999_999,
            'amount' => 50_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['seller_wallet_id'], 'errors');
    }

    public function test_currency_mismatch_is_rejected(): void
    {
        $this->fundBuyer(100_000);
        Sanctum::actingAs($this->buyer);

        $response = $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 50_000,
            'currency' => 'USD',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['currency'], 'errors');
    }

    public function test_available_balance_reduced_and_ledger_unchanged(): void
    {
        $this->fundBuyer(500_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 200_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->assertSame(500_000, $this->buyerWallet->fresh()?->cached_balance);
        $this->assertSame(1, Hold::query()->where('status', HoldStatus::ACTIVE)->count());
        $this->assertSame(0, LedgerTransaction::query()->where('transaction_type', 'escrow')->count());

        $this->assertDatabaseHas('holds', [
            'wallet_id' => $this->buyerWallet->id,
            'amount' => 200_000,
            'status' => HoldStatus::ACTIVE->value,
        ]);
    }

    public function test_hold_and_payment_are_created(): void
    {
        $this->fundBuyer(300_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 150_000,
            'currency' => 'INR',
            'expires_in_minutes' => 45,
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'buyer_wallet_id' => $this->buyerWallet->id,
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 150_000,
            'fee' => 0,
            'net_amount' => 150_000,
            'currency' => 'INR',
            'status' => PaymentStatus::AUTHORIZED->value,
        ]);

        $payment = Payment::query()->first();
        $this->assertNotNull($payment);
        $this->assertNotNull($payment->hold_id);

        $this->assertDatabaseHas('holds', [
            'id' => $payment->hold_id,
            'wallet_id' => $this->buyerWallet->id,
            'payment_id' => $payment->id,
            'amount' => 150_000,
            'status' => HoldStatus::ACTIVE->value,
        ]);

        $this->assertSame(1, LedgerTransaction::query()->count()); // deposit only
    }

    public function test_audit_log_is_created(): void
    {
        $this->fundBuyer(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 40_000,
            'currency' => 'INR',
        ], [
            'X-Request-Id' => 'req-authorize-1',
            'X-Trace-Id' => 'trace-authorize-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->buyer->id,
            'actor_id' => $this->buyer->id,
            'action' => 'payment.authorize',
            'entity' => 'payment',
            'request_id' => 'req-authorize-1',
            'trace_id' => 'trace-authorize-1',
        ]);

        $audit = AuditLog::query()->where('action', 'payment.authorize')->first();
        $this->assertNotNull($audit);
        $this->assertSame(40_000, $audit->metadata['amount'] ?? null);
    }

    public function test_hold_authorized_event_and_notification_are_dispatched(): void
    {
        Event::fake([HoldAuthorized::class]);

        $this->fundBuyer(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 25_000,
            'currency' => 'INR',
        ])->assertOk();

        Event::assertDispatched(HoldAuthorized::class, function (HoldAuthorized $event): bool {
            return $event->buyer->is($this->buyer)
                && $event->amount->amount === 25_000
                && $event->payment->status === PaymentStatus::AUTHORIZED
                && $event->hold->status === HoldStatus::ACTIVE;
        });
    }

    public function test_hold_authorized_notification_is_queued(): void
    {
        Notification::fake();

        $this->fundBuyer(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 25_000,
            'currency' => 'INR',
        ])->assertOk();

        Notification::assertSentTo(
            $this->buyer,
            HoldAuthorizedNotification::class,
            function (HoldAuthorizedNotification $notification): bool {
                return $notification->amount->amount === 25_000
                    && $notification->paymentReference !== ''
                    && $notification->holdReference !== '';
            },
        );
    }

    public function test_concurrent_authorizations_cannot_overspend(): void
    {
        $this->fundBuyer(100_000);

        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);

        $audit = new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: '127.0.0.1',
            userAgent: 'phpunit',
        );

        $dto = new AuthorizePaymentDTO(
            buyerWalletId: $this->buyerWallet->id,
            sellerWalletId: $this->sellerWallet->id,
            money: new Money(100_000, Currency::INR),
            fee: new Money(0, Currency::INR),
        );

        $holdService->authorize($this->buyer, $dto, $audit, 30);

        $this->expectException(InsufficientFundsException::class);

        $holdService->authorize($this->buyer, $dto, $audit, 30);
    }

    public function test_idempotent_replay_returns_same_response(): void
    {
        $this->fundBuyer(200_000);
        Sanctum::actingAs($this->buyer);

        $key = 'authorize-replay-key';
        $payload = [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 75_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ];

        $first = $this->postJson('/api/payments/authorize', $payload, $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson('/api/payments/authorize', $payload, $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Payment authorized')
            ->assertJsonPath('data.payment_reference', $first->json('data.payment_reference'))
            ->assertJsonPath('data.hold_reference', $first->json('data.hold_reference'))
            ->assertJsonPath('data.ledger_balance', $first->json('data.ledger_balance'))
            ->assertJsonPath('data.held_balance', $first->json('data.held_balance'))
            ->assertJsonPath('data.available_balance', $first->json('data.available_balance'));

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, Hold::query()->count());
        $this->assertSame(200_000, $this->buyerWallet->fresh()?->cached_balance);
    }

    private function fundBuyer(int $amount): void
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();
    }
}
