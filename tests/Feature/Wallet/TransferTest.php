<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Events\MoneyTransferred;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\MoneyTransferredNotification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class TransferTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $sender;

    private User $recipient;

    private Wallet $senderWallet;

    private Wallet $recipientWallet;

    private LedgerAccount $senderAccount;

    private LedgerAccount $recipientAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = User::factory()->create();
        $this->recipient = User::factory()->create();

        $this->senderWallet = Wallet::query()->create([
            'user_id' => $this->sender->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $this->recipientWallet = Wallet::query()->create([
            'user_id' => $this->recipient->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $this->senderAccount = LedgerAccount::query()->create([
            'wallet_id' => $this->senderWallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);

        $this->recipientAccount = LedgerAccount::query()->create([
            'wallet_id' => $this->recipientWallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);
    }

    public function test_successful_transfer(): void
    {
        $this->fundSender(250_000);
        Sanctum::actingAs($this->sender);

        $response = $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 250_000,
            'currency' => 'INR',
            'description' => 'Payment for design work',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Transfer completed successfully')
            ->assertJsonPath('data.sender_balance', 0)
            ->assertJsonPath('data.recipient_balance', 250_000)
            ->assertJsonPath('data.available_balance', 0)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'transaction_reference',
                    'sender_balance',
                    'recipient_balance',
                    'available_balance',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.transaction_reference'));
    }

    public function test_recipient_not_found(): void
    {
        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $response = $this->postJson('/api/wallet/transfer', [
            'recipient_id' => 999_999,
            'amount' => 1_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['recipient_id'], 'errors');
    }

    public function test_transfer_to_self_is_rejected(): void
    {
        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $response = $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->sender->id,
            'amount' => 1_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['recipient_id'], 'errors');
    }

    public function test_insufficient_funds_is_rejected(): void
    {
        $this->fundSender(1_000);
        Sanctum::actingAs($this->sender);

        $response = $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 10_000,
            'currency' => 'INR',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['amount'], 'errors');

        $this->assertSame(1_000, $this->senderWallet->fresh()?->cached_balance);
        $this->assertSame(0, $this->recipientWallet->fresh()?->cached_balance);
    }

    public function test_currency_mismatch_is_rejected(): void
    {
        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $response = $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 1_000,
            'currency' => 'USD',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['currency'], 'errors');
    }

    public function test_ledger_remains_balanced_after_transfer(): void
    {
        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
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
            'transaction_type' => TransactionType::TRANSFER->value,
        ]);

        $this->assertDatabaseHas('ledger_entries', [
            'ledger_account_id' => $this->senderAccount->id,
            'entry_type' => EntryType::CREDIT->value,
            'amount' => 4_000,
        ]);

        $this->assertDatabaseHas('ledger_entries', [
            'ledger_account_id' => $this->recipientAccount->id,
            'entry_type' => EntryType::DEBIT->value,
            'amount' => 4_000,
        ]);
    }

    public function test_sender_and_recipient_balances_are_updated(): void
    {
        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 3_500,
            'currency' => 'INR',
        ])->assertOk();

        $this->assertSame(6_500, $this->senderWallet->fresh()?->cached_balance);
        $this->assertSame(3_500, $this->recipientWallet->fresh()?->cached_balance);
    }

    public function test_audit_logs_are_created_for_sender_and_recipient(): void
    {
        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 2_000,
            'currency' => 'INR',
            'description' => 'Design work',
        ], [
            'X-Request-Id' => 'req-transfer-1',
            'X-Trace-Id' => 'trace-transfer-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->sender->id,
            'actor_id' => $this->sender->id,
            'action' => 'wallet.transfer.sent',
            'request_id' => 'req-transfer-1',
            'trace_id' => 'trace-transfer-1',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->recipient->id,
            'actor_id' => $this->sender->id,
            'action' => 'wallet.transfer.received',
            'request_id' => 'req-transfer-1',
            'trace_id' => 'trace-transfer-1',
        ]);

        $this->assertSame(2, AuditLog::query()->where('entity', 'ledger_transaction')->whereIn('action', [
            'wallet.transfer.sent',
            'wallet.transfer.received',
        ])->count());
    }

    public function test_money_transferred_event_is_dispatched(): void
    {
        Event::fake([MoneyTransferred::class]);

        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertOk();

        Event::assertDispatched(MoneyTransferred::class, function (MoneyTransferred $event): bool {
            return $event->sender->is($this->sender)
                && $event->recipient->is($this->recipient)
                && $event->amount->amount === 1_000
                && $event->amount->currency === Currency::INR;
        });
    }

    public function test_transfer_notification_is_queued(): void
    {
        Notification::fake();

        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertOk();

        Notification::assertSentTo($this->sender, MoneyTransferredNotification::class);
        Notification::assertSentTo(
            $this->recipient,
            MoneyTransferredNotification::class,
            function (MoneyTransferredNotification $notification): bool {
                return $notification->amount->amount === 1_000
                    && $notification->role === 'recipient'
                    && $notification->transactionReference !== '';
            },
        );
    }

    public function test_wallets_are_locked_in_ascending_primary_key_order(): void
    {
        $this->fundSender(10_000);
        Sanctum::actingAs($this->sender);

        /** @var list<array{sql: string, bindings: list<mixed>}> $lockQueries */
        $lockQueries = [];

        DB::listen(static function (QueryExecuted $query) use (&$lockQueries): void {
            $sql = strtolower($query->sql);

            if (
                str_contains($sql, 'wallets')
                && str_contains($sql, 'for update')
                && str_contains($sql, 'order by')
            ) {
                $lockQueries[] = [
                    'sql' => $query->sql,
                    'bindings' => $query->bindings,
                ];
            }
        });

        $expectedAscendingIds = [
            min($this->senderWallet->id, $this->recipientWallet->id),
            max($this->senderWallet->id, $this->recipientWallet->id),
        ];

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 1_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->assertNotEmpty($lockQueries);

        $multiWalletLock = null;

        foreach ($lockQueries as $lockQuery) {
            $boundIds = array_values(array_filter(
                $lockQuery['bindings'],
                static fn (mixed $binding): bool => is_int($binding) || (is_string($binding) && ctype_digit($binding)),
            ));
            $boundIds = array_map(static fn (mixed $id): int => (int) $id, $boundIds);

            if (count($boundIds) >= 2) {
                $multiWalletLock = [
                    'sql' => $lockQuery['sql'],
                    'bindings' => $boundIds,
                ];
                break;
            }
        }

        $this->assertNotNull($multiWalletLock);
        $this->assertMatchesRegularExpression(
            '/order by [`"]id[`"] asc/i',
            $multiWalletLock['sql'],
        );
        $this->assertSame(
            $expectedAscendingIds,
            array_slice($multiWalletLock['bindings'], 0, 2),
        );
    }

    public function test_transfer_cannot_create_negative_balance(): void
    {
        $this->fundSender(5_000);
        Sanctum::actingAs($this->sender);

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 5_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->assertSame(0, $this->senderWallet->fresh()?->cached_balance);

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->recipient->id,
            'amount' => 1,
            'currency' => 'INR',
        ])->assertUnprocessable();

        $this->assertSame(0, $this->senderWallet->fresh()?->cached_balance);
        $this->assertGreaterThanOrEqual(0, (int) $this->senderWallet->fresh()?->cached_balance);
    }

    private function fundSender(int $amount): void
    {
        Sanctum::actingAs($this->sender);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();
    }
}
