<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\DTOs\Ledger\LedgerEntryData;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\InvalidLedgerEntryException;
use App\Exceptions\LedgerMismatchException;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\LedgerService;
use App\Services\WalletService;
use App\ValueObjects\Money;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LedgerEngineTest extends TestCase
{
    use RefreshDatabase;

    private LedgerService $ledgerService;

    private WalletService $walletService;

    private LedgerAccount $walletAccount;

    private LedgerAccount $worldAccount;

    private LedgerAccount $feeAccount;

    private Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ledgerService = $this->app->make(LedgerService::class);
        $this->walletService = $this->app->make(WalletService::class);

        $user = User::factory()->create();

        $this->wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => Currency::USD,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $this->walletAccount = LedgerAccount::query()->create([
            'wallet_id' => $this->wallet->id,
            'type' => AccountType::WALLET,
            'name' => 'Wallet',
            'currency' => Currency::USD,
            'is_system' => false,
        ]);

        $this->worldAccount = LedgerAccount::query()->create([
            'wallet_id' => null,
            'type' => AccountType::WORLD,
            'name' => 'World',
            'currency' => Currency::USD,
            'is_system' => true,
        ]);

        $this->feeAccount = LedgerAccount::query()->create([
            'wallet_id' => null,
            'type' => AccountType::PLATFORM_FEE,
            'name' => 'Platform Fee',
            'currency' => Currency::USD,
            'is_system' => true,
        ]);
    }

    public function test_balanced_two_leg_transaction_succeeds(): void
    {
        $amount = new Money(10_000, Currency::USD);

        $transaction = $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, $amount),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, $amount),
            ],
            description: 'Test deposit',
        );

        $this->assertSame(TransactionStatus::POSTED, $transaction->status);
        $this->assertSame(TransactionType::DEPOSIT, $transaction->transaction_type);
        $this->assertCount(2, $transaction->ledgerEntries);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertDatabaseCount('ledger_transactions', 1);
    }

    public function test_balanced_multi_leg_transaction_succeeds(): void
    {
        $gross = new Money(10_000, Currency::USD);
        $fee = new Money(300, Currency::USD);
        $net = new Money(9_700, Currency::USD);

        $transaction = $this->ledgerService->createTransaction(
            type: TransactionType::TRANSFER,
            entries: [
                new LedgerEntryData($this->worldAccount->id, EntryType::DEBIT, $gross),
                new LedgerEntryData($this->walletAccount->id, EntryType::CREDIT, $net),
                new LedgerEntryData($this->feeAccount->id, EntryType::CREDIT, $fee),
            ],
            description: 'Multi-leg split',
        );

        $this->assertSame(TransactionStatus::POSTED, $transaction->status);
        $this->assertCount(3, $transaction->ledgerEntries);
        $this->assertDatabaseCount('ledger_entries', 3);
    }

    public function test_unbalanced_transaction_fails(): void
    {
        $this->expectException(LedgerMismatchException::class);

        $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, new Money(10_000, Currency::USD)),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, new Money(9_000, Currency::USD)),
            ],
        );
    }

    public function test_zero_amount_is_rejected(): void
    {
        $this->expectException(InvalidLedgerEntryException::class);

        $this->ledgerService->validateBalanced([
            new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, new Money(0, Currency::USD)),
            new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, new Money(0, Currency::USD)),
        ]);
    }

    public function test_negative_amount_is_rejected(): void
    {
        $this->expectException(InvalidLedgerEntryException::class);

        $this->ledgerService->validateBalanced([
            new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, new Money(-100, Currency::USD)),
            new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, new Money(-100, Currency::USD)),
        ]);
    }

    public function test_currency_mismatch_is_rejected(): void
    {
        $eurAccount = LedgerAccount::query()->create([
            'wallet_id' => null,
            'type' => AccountType::WORLD,
            'name' => 'World EUR',
            'currency' => Currency::EUR,
            'is_system' => true,
        ]);

        $this->expectException(CurrencyMismatchException::class);

        $this->ledgerService->createTransaction(
            type: TransactionType::TRANSFER,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, new Money(100, Currency::USD)),
                new LedgerEntryData($eurAccount->id, EntryType::CREDIT, new Money(100, Currency::EUR)),
            ],
        );
    }

    public function test_missing_account_is_rejected(): void
    {
        $this->expectException(InvalidLedgerEntryException::class);

        $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData(999_999, EntryType::DEBIT, new Money(100, Currency::USD)),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, new Money(100, Currency::USD)),
            ],
        );
    }

    public function test_balance_is_calculated_from_ledger_entries(): void
    {
        $amount = new Money(5_000, Currency::USD);

        $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, $amount),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, $amount),
            ],
        );

        $balance = $this->ledgerService->getAccountBalance($this->walletAccount);

        $this->assertTrue($balance->equals(new Money(5_000, Currency::USD)));
        $this->assertSame(0, $this->wallet->fresh()?->cached_balance);
    }

    public function test_wallet_service_ledger_and_available_balance(): void
    {
        $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, new Money(10_000, Currency::USD)),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, new Money(10_000, Currency::USD)),
            ],
        );

        $seller = User::factory()->create();
        $sellerWallet = Wallet::query()->create([
            'user_id' => $seller->id,
            'currency' => Currency::USD,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'buyer_wallet_id' => $this->wallet->id,
            'seller_wallet_id' => $sellerWallet->id,
            'amount' => 2_500,
            'fee' => 0,
            'net_amount' => 2_500,
            'currency' => Currency::USD,
            'status' => PaymentStatus::AUTHORIZED,
        ]);

        Hold::query()->create([
            'wallet_id' => $this->wallet->id,
            'payment_id' => $payment->id,
            'amount' => 2_500,
            'status' => HoldStatus::ACTIVE,
            'expires_at' => Carbon::now()->addHour(),
        ]);

        $ledgerBalance = $this->walletService->getLedgerBalance($this->wallet);
        $availableBalance = $this->walletService->getAvailableBalance($this->wallet);

        $this->assertTrue($ledgerBalance->equals(new Money(10_000, Currency::USD)));
        $this->assertTrue($availableBalance->equals(new Money(7_500, Currency::USD)));
    }

    public function test_recalculate_balance_updates_cache_from_ledger(): void
    {
        $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, new Money(4_200, Currency::USD)),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, new Money(4_200, Currency::USD)),
            ],
        );

        $balance = $this->walletService->recalculateBalance($this->wallet);

        $this->assertTrue($balance->equals(new Money(4_200, Currency::USD)));
        $this->assertSame(4_200, $this->wallet->fresh()?->cached_balance);
    }

    public function test_reverse_transaction_appends_opposite_entries(): void
    {
        $amount = new Money(3_000, Currency::USD);

        $original = $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, $amount),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, $amount),
            ],
        );

        $originalEntryIds = $original->ledgerEntries->pluck('id')->all();

        $reversal = $this->ledgerService->reverseTransaction($original);

        $original->refresh();

        $this->assertSame(TransactionStatus::REVERSED, $original->status);
        $this->assertSame(TransactionStatus::POSTED, $reversal->status);
        $this->assertSame(TransactionType::REVERSAL, $reversal->transaction_type);
        $this->assertSame($original->id, $reversal->reversed_transaction_id);
        $this->assertDatabaseCount('ledger_transactions', 2);
        $this->assertDatabaseCount('ledger_entries', 4);

        foreach ($originalEntryIds as $entryId) {
            $this->assertDatabaseHas('ledger_entries', ['id' => $entryId]);
        }

        $this->assertTrue(
            $this->ledgerService->getAccountBalance($this->walletAccount)->isZero(),
        );
    }

    public function test_ledger_remains_append_only_after_reversal(): void
    {
        $amount = new Money(1_500, Currency::USD);

        $original = $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: [
                new LedgerEntryData($this->walletAccount->id, EntryType::DEBIT, $amount),
                new LedgerEntryData($this->worldAccount->id, EntryType::CREDIT, $amount),
            ],
        );

        /** @var LedgerEntry $firstEntry */
        $firstEntry = $original->ledgerEntries->firstOrFail();
        $originalAmount = $firstEntry->amount;
        $originalType = $firstEntry->entry_type;

        $this->ledgerService->reverseTransaction($original);

        $firstEntry->refresh();

        $this->assertSame($originalAmount, $firstEntry->amount);
        $this->assertSame($originalType, $firstEntry->entry_type);
        $this->assertDatabaseCount('ledger_entries', 4);
        $this->assertSame(4, LedgerEntry::query()->count());
    }

    public function test_ledger_accounts_are_locked_in_ascending_primary_key_order(): void
    {
        $amount = new Money(100, Currency::USD);

        /** @var list<array{sql: string, bindings: list<mixed>}> $lockQueries */
        $lockQueries = [];

        DB::listen(static function (QueryExecuted $query) use (&$lockQueries): void {
            $sql = strtolower($query->sql);

            if (
                str_contains($sql, 'ledger_accounts')
                && str_contains($sql, 'for update')
            ) {
                $lockQueries[] = [
                    'sql' => $query->sql,
                    'bindings' => $query->bindings,
                ];
            }
        });

        // Intentionally supply legs in descending primary-key order so the
        // lock query must re-order ids — not follow entry order.
        $legsByDescendingId = [
            $this->walletAccount->id => new LedgerEntryData(
                $this->walletAccount->id,
                EntryType::DEBIT,
                $amount,
            ),
            $this->worldAccount->id => new LedgerEntryData(
                $this->worldAccount->id,
                EntryType::CREDIT,
                $amount,
            ),
        ];
        krsort($legsByDescendingId, SORT_NUMERIC);

        $expectedAscendingIds = [
            min($this->walletAccount->id, $this->worldAccount->id),
            max($this->walletAccount->id, $this->worldAccount->id),
        ];

        $this->assertNotSame(
            $expectedAscendingIds,
            array_keys($legsByDescendingId),
            'Test setup must present account ids in non-ascending entry order.',
        );

        $this->ledgerService->createTransaction(
            type: TransactionType::DEPOSIT,
            entries: array_values($legsByDescendingId),
        );

        $this->assertNotEmpty($lockQueries);

        foreach ($lockQueries as $lockQuery) {
            $this->assertMatchesRegularExpression(
                '/order by [`"]id[`"] asc/i',
                $lockQuery['sql'],
                'lockForUpdate() must ORDER BY id ASC for deterministic lock order.',
            );

            $boundIds = array_values(array_filter(
                $lockQuery['bindings'],
                static fn (mixed $binding): bool => is_int($binding) || (is_string($binding) && ctype_digit($binding)),
            ));

            $boundIds = array_map(static fn (mixed $id): int => (int) $id, $boundIds);

            $this->assertSame(
                $expectedAscendingIds,
                $boundIds,
                'whereIn bindings for locked accounts must be ascending primary keys.',
            );
        }
    }
}
