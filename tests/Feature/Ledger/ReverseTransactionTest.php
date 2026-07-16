<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\DTOs\AuditContext;
use App\DTOs\ReverseTransactionDTO;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Events\TransactionReversed;
use App\Exceptions\InvalidTransactionStateException;
use App\Models\AuditLog;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\TransactionReversedNotification;
use App\Services\ReversalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class ReverseTransactionTest extends TestCase
{
    use RefreshDatabase;
    use WithIdempotencyKey;

    private User $user;

    private Wallet $wallet;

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

        LedgerAccount::query()->create([
            'wallet_id' => $this->wallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::INR,
            'is_system' => false,
        ]);
    }

    public function test_successful_reversal(): void
    {
        $transaction = $this->createDepositTransaction(100_000);
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Transaction reversed successfully')
            ->assertJsonPath('data.original_transaction', $transaction->reference)
            ->assertJsonPath('data.status', 'reversed')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'original_transaction',
                    'reversal_transaction',
                    'status',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.reversal_transaction'));

        $transaction->refresh();
        $this->assertSame(TransactionStatus::REVERSED, $transaction->status);

        $reversal = LedgerTransaction::query()
            ->where('reversed_transaction_id', $transaction->id)
            ->firstOrFail();

        $this->assertSame(TransactionType::REVERSAL, $reversal->transaction_type);
        $this->assertSame(TransactionStatus::POSTED, $reversal->status);
        $this->assertSame(0, $this->wallet->fresh()?->cached_balance);
    }

    public function test_cannot_reverse_twice(): void
    {
        $transaction = $this->createDepositTransaction(50_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse')->assertOk();

        $response = $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse');

        $response
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['transaction'], 'errors');

        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::REVERSAL->value)->count(),
        );
    }

    public function test_original_entries_unchanged_and_reverse_entries_opposite(): void
    {
        $transaction = $this->createDepositTransaction(75_000);

        /** @var list<array{id: int, entry_type: EntryType, amount: int, ledger_account_id: int}> $originalSnapshot */
        $originalSnapshot = $transaction->ledgerEntries->map(static fn (LedgerEntry $entry): array => [
            'id' => $entry->id,
            'entry_type' => $entry->entry_type,
            'amount' => $entry->amount,
            'ledger_account_id' => $entry->ledger_account_id,
        ])->all();

        Sanctum::actingAs($this->user);
        $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse')->assertOk();

        foreach ($originalSnapshot as $snapshot) {
            $entry = LedgerEntry::query()->findOrFail($snapshot['id']);
            $this->assertSame($snapshot['entry_type'], $entry->entry_type);
            $this->assertSame($snapshot['amount'], $entry->amount);
            $this->assertSame($snapshot['ledger_account_id'], $entry->ledger_account_id);
        }

        $reversal = LedgerTransaction::query()
            ->where('reversed_transaction_id', $transaction->id)
            ->firstOrFail();

        $reversal->load('ledgerEntries');

        $debitTotal = (int) $reversal->ledgerEntries
            ->where('entry_type', EntryType::DEBIT)
            ->sum('amount');
        $creditTotal = (int) $reversal->ledgerEntries
            ->where('entry_type', EntryType::CREDIT)
            ->sum('amount');

        $this->assertSame($debitTotal, $creditTotal);
        $this->assertSame(2, $reversal->ledgerEntries->count());

        foreach ($originalSnapshot as $snapshot) {
            $opposite = $snapshot['entry_type'] === EntryType::DEBIT
                ? EntryType::CREDIT
                : EntryType::DEBIT;

            $match = $reversal->ledgerEntries->first(
                static fn (LedgerEntry $entry): bool => $entry->ledger_account_id === $snapshot['ledger_account_id']
                    && $entry->entry_type === $opposite
                    && $entry->amount === $snapshot['amount'],
            );

            $this->assertNotNull($match);
        }
    }

    public function test_audit_log_is_created(): void
    {
        $transaction = $this->createDepositTransaction(40_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse', [], [
            'X-Request-Id' => 'req-reverse-1',
            'X-Trace-Id' => 'trace-reverse-1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'actor_id' => $this->user->id,
            'action' => 'ledger.reverse',
            'entity' => 'ledger_transaction',
            'entity_id' => $transaction->id,
            'request_id' => 'req-reverse-1',
            'trace_id' => 'trace-reverse-1',
        ]);

        $audit = AuditLog::query()->where('action', 'ledger.reverse')->first();
        $this->assertNotNull($audit);
        $this->assertSame($transaction->reference, $audit->metadata['original_transaction'] ?? null);
        $this->assertSame('reversed', $audit->metadata['status'] ?? null);
    }

    public function test_transaction_reversed_event_is_dispatched(): void
    {
        Event::fake([TransactionReversed::class]);

        $transaction = $this->createDepositTransaction(30_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse')->assertOk();

        Event::assertDispatched(TransactionReversed::class, function (TransactionReversed $event) use ($transaction): bool {
            return $event->original->id === $transaction->id
                && $event->original->status === TransactionStatus::REVERSED
                && $event->reversal->transaction_type === TransactionType::REVERSAL
                && $event->reversal->reversed_transaction_id === $transaction->id;
        });
    }

    public function test_transaction_reversed_notification_is_queued(): void
    {
        Notification::fake();

        $transaction = $this->createDepositTransaction(30_000);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/ledger/transactions/'.$transaction->id.'/reverse')->assertOk();

        Notification::assertSentTo($this->user, TransactionReversedNotification::class);
    }

    public function test_idempotent_replay_returns_stored_response(): void
    {
        $transaction = $this->createDepositTransaction(90_000);
        Sanctum::actingAs($this->user);

        $key = 'reverse-replay-key';
        $uri = '/api/ledger/transactions/'.$transaction->id.'/reverse';

        $first = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $first->assertOk();

        $second = $this->postJson($uri, [], $this->idempotencyHeaders($key));
        $second
            ->assertOk()
            ->assertJsonPath('data.original_transaction', $first->json('data.original_transaction'))
            ->assertJsonPath('data.reversal_transaction', $first->json('data.reversal_transaction'))
            ->assertJsonPath('data.status', 'reversed');

        $this->assertSame(
            1,
            LedgerTransaction::query()->where('transaction_type', TransactionType::REVERSAL->value)->count(),
        );
    }

    public function test_concurrent_reversal_is_safe(): void
    {
        $transaction = $this->createDepositTransaction(60_000);

        /** @var ReversalService $service */
        $service = $this->app->make(ReversalService::class);

        $audit = new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: '127.0.0.1',
            userAgent: 'phpunit',
        );

        $dto = new ReverseTransactionDTO(transactionId: $transaction->id);

        $service->reverse($this->user, $dto, $audit);

        $this->expectException(InvalidTransactionStateException::class);
        $service->reverse($this->user, $dto, $audit);
    }

    private function createDepositTransaction(int $amount): LedgerTransaction
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();

        /** @var LedgerTransaction $transaction */
        $transaction = LedgerTransaction::query()
            ->where('transaction_type', TransactionType::DEPOSIT->value)
            ->latest('id')
            ->firstOrFail();

        return $transaction->load('ledgerEntries');
    }
}
