<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Events\MoneyWithdrawn;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\MoneyWithdrawnNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class WithdrawTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $user;

    private Wallet $wallet;

    private LedgerAccount $walletAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();

        $this->wallet = Wallet::query()->create([
            'user_id' => $this->user->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $this->walletAccount = LedgerAccount::query()->create([
            'wallet_id' => $this->wallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);
    }

    public function test_successful_withdrawal(): void
    {
        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/withdraw', [
            'amount' => 4_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Withdrawal successful')
            ->assertJsonPath('data.ledger_balance', 6_000)
            ->assertJsonPath('data.available_balance', 6_000)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'transaction_reference',
                    'ledger_balance',
                    'available_balance',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.transaction_reference'));
    }

    public function test_insufficient_funds_is_rejected(): void
    {
        $this->fundWallet(1_000);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/withdraw', [
            'amount' => 10_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['amount'], 'errors');

        $this->assertSame(1_000, $this->wallet->fresh()?->cached_balance);
    }

    public function test_zero_amount_is_rejected(): void
    {
        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/withdraw', [
            'amount' => 0,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['amount'], 'errors');
    }

    public function test_negative_amount_is_rejected(): void
    {
        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/withdraw', [
            'amount' => -100,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['amount'], 'errors');
    }

    public function test_currency_mismatch_is_rejected(): void
    {
        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/withdraw', [
            'amount' => 1_000,
            'currency' => 'USD',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['currency'], 'errors');
    }

    public function test_ledger_remains_balanced_after_withdrawal(): void
    {
        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 4_000,
            'currency' => 'INR',
        ])->assertOk();

        $debitTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');

        $creditTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        $this->assertSame($debitTotal, $creditTotal);

        $this->assertDatabaseHas('ledger_transactions', [
            'transaction_type' => TransactionType::WITHDRAW->value,
        ]);

        $worldAccount = LedgerAccount::query()
            ->where('type', AccountType::WORLD)
            ->where('currency', Currency::INR)
            ->first();

        $this->assertNotNull($worldAccount);

        $this->assertDatabaseHas('ledger_entries', [
            'ledger_account_id' => $this->walletAccount->id,
            'entry_type' => EntryType::CREDIT->value,
            'amount' => 4_000,
        ]);

        $this->assertDatabaseHas('ledger_entries', [
            'ledger_account_id' => $worldAccount->id,
            'entry_type' => EntryType::DEBIT->value,
            'amount' => 4_000,
        ]);
    }

    public function test_wallet_cached_balance_is_updated(): void
    {
        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 3_500,
            'currency' => 'INR',
        ])->assertOk();

        $this->assertSame(6_500, $this->wallet->fresh()?->cached_balance);
    }

    public function test_audit_log_is_created(): void
    {
        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 2_000,
            'currency' => 'INR',
        ], [
            'X-Request-Id' => 'req-withdraw-1',
            'X-Trace-Id' => 'trace-withdraw-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'actor_id' => $this->user->id,
            'action' => 'wallet.withdraw',
            'entity' => 'ledger_transaction',
            'request_id' => 'req-withdraw-1',
            'trace_id' => 'trace-withdraw-1',
        ]);

        $auditLog = AuditLog::query()
            ->where('action', 'wallet.withdraw')
            ->first();

        $this->assertNotNull($auditLog);
        $this->assertSame(2_000, $auditLog->metadata['amount'] ?? null);
        $this->assertSame('INR', $auditLog->metadata['currency'] ?? null);
    }

    public function test_money_withdrawn_event_is_dispatched(): void
    {
        Event::fake([MoneyWithdrawn::class]);

        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertOk();

        Event::assertDispatched(MoneyWithdrawn::class, function (MoneyWithdrawn $event): bool {
            return $event->user->is($this->user)
                && $event->amount->amount === 1_000
                && $event->amount->currency === Currency::INR;
        });
    }

    public function test_withdraw_notification_is_queued(): void
    {
        Notification::fake();

        $this->fundWallet(10_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertOk();

        Notification::assertSentTo(
            $this->user,
            MoneyWithdrawnNotification::class,
            function (MoneyWithdrawnNotification $notification): bool {
                return $notification->amount->amount === 1_000
                    && $notification->amount->currency === Currency::INR
                    && $notification->transactionReference !== '';
            },
        );
    }

    public function test_withdrawal_cannot_create_negative_balance(): void
    {
        $this->fundWallet(5_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 5_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->assertSame(0, $this->wallet->fresh()?->cached_balance);

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 1,
            'currency' => 'INR',
        ])->assertUnprocessable();

        $this->assertSame(0, $this->wallet->fresh()?->cached_balance);
        $this->assertGreaterThanOrEqual(0, (int) $this->wallet->fresh()?->cached_balance);
    }

    public function test_unauthenticated_withdraw_is_rejected(): void
    {
        $response = $this->postJson('/api/wallet/withdraw', [
            'amount' => 1_000,
            'currency' => 'INR',
        ]);

        $response->assertUnauthorized();
    }

    private function fundWallet(int $amount): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();
    }
}
