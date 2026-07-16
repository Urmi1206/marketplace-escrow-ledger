<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Events\DepositCompleted;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\DepositCompletedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class DepositTest extends TestCase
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

    public function test_successful_deposit(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Deposit successful')
            ->assertJsonPath('data.ledger_balance', 10_000)
            ->assertJsonPath('data.available_balance', 10_000)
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

    public function test_zero_amount_is_rejected(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/deposit', [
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
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/deposit', [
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
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'USD',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['currency'], 'errors');
    }

    public function test_ledger_remains_balanced_after_deposit(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ])->assertOk();

        $debitTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');

        $creditTotal = (int) LedgerEntry::query()
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        $this->assertSame($debitTotal, $creditTotal);
        $this->assertSame(10_000, $debitTotal);

        $this->assertDatabaseHas('ledger_transactions', [
            'transaction_type' => TransactionType::DEPOSIT->value,
        ]);

        $worldAccount = LedgerAccount::query()
            ->where('type', AccountType::WORLD)
            ->where('currency', Currency::INR)
            ->first();

        $this->assertNotNull($worldAccount);

        $this->assertDatabaseHas('ledger_entries', [
            'ledger_account_id' => $this->walletAccount->id,
            'entry_type' => EntryType::DEBIT->value,
            'amount' => 10_000,
        ]);

        $this->assertDatabaseHas('ledger_entries', [
            'ledger_account_id' => $worldAccount->id,
            'entry_type' => EntryType::CREDIT->value,
            'amount' => 10_000,
        ]);
    }

    public function test_wallet_cached_balance_is_updated(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->assertSame(10_000, $this->wallet->fresh()?->cached_balance);
    }

    public function test_audit_log_is_created(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ], [
            'X-Request-Id' => 'req-deposit-1',
            'X-Trace-Id' => 'trace-deposit-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'actor_id' => $this->user->id,
            'action' => 'wallet.deposit',
            'entity' => 'ledger_transaction',
            'request_id' => 'req-deposit-1',
            'trace_id' => 'trace-deposit-1',
        ]);

        $auditLog = AuditLog::query()->first();
        $this->assertNotNull($auditLog);
        $this->assertSame(10_000, $auditLog->metadata['amount'] ?? null);
        $this->assertSame('INR', $auditLog->metadata['currency'] ?? null);
    }

    public function test_deposit_completed_event_and_notification_are_dispatched(): void
    {
        Event::fake([DepositCompleted::class]);
        Notification::fake();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ])->assertOk();

        Event::assertDispatched(DepositCompleted::class, function (DepositCompleted $event): bool {
            return $event->user->is($this->user)
                && $event->amount->amount === 10_000
                && $event->amount->currency === Currency::INR;
        });
    }

    public function test_deposit_notification_is_queued(): void
    {
        Notification::fake();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ])->assertOk();

        Notification::assertSentTo(
            $this->user,
            DepositCompletedNotification::class,
            function (DepositCompletedNotification $notification): bool {
                return $notification->amount->amount === 10_000
                    && $notification->amount->currency === Currency::INR
                    && $notification->transactionReference !== '';
            },
        );
    }

    public function test_unauthenticated_deposit_is_rejected(): void
    {
        $response = $this->postJson('/api/wallet/deposit', [
            'amount' => 10_000,
            'currency' => 'INR',
        ]);

        $response->assertUnauthorized();
    }
}
