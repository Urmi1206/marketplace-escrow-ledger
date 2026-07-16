<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Console\Commands\LedgerReconciliationCommand;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Enums\HoldStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\ReconciliationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class LedgerReconciliationTest extends TestCase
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

        Storage::fake('local');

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

    public function test_balanced_ledger_passes(): void
    {
        $this->deposit(100_000);

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertTrue($result->passed);
        $this->assertSame(0, $result->report->discrepancyCount());
        $this->assertTrue($result->report->checks['ledger_balanced']);
        $this->assertTrue($result->report->checks['wallet_balances_match']);
        $this->assertTrue($result->report->checks['holds_valid']);
        $this->assertTrue($result->report->checks['money_conserved']);
        $this->assertNotNull($result->report->reportPath);
        Storage::disk('local')->assertExists((string) $result->report->reportPath);
    }

    public function test_broken_ledger_is_detected(): void
    {
        $this->deposit(50_000);

        $world = LedgerAccount::query()
            ->where('type', AccountType::WORLD)
            ->where('currency', Currency::INR)
            ->firstOrFail();

        $walletAccount = LedgerAccount::query()
            ->where('wallet_id', $this->buyerWallet->id)
            ->firstOrFail();

        $transaction = LedgerTransaction::query()->create([
            'reference' => (string) Str::uuid(),
            'transaction_type' => TransactionType::DEPOSIT,
            'description' => 'Broken unbalanced transaction',
            'status' => TransactionStatus::POSTED,
            'created_by' => $this->buyer->id,
        ]);

        LedgerEntry::query()->create([
            'ledger_transaction_id' => $transaction->id,
            'ledger_account_id' => $walletAccount->id,
            'entry_type' => EntryType::DEBIT,
            'amount' => 10_000,
            'currency' => Currency::INR,
        ]);

        LedgerEntry::query()->create([
            'ledger_transaction_id' => $transaction->id,
            'ledger_account_id' => $world->id,
            'entry_type' => EntryType::CREDIT,
            'amount' => 1_000,
            'currency' => Currency::INR,
        ]);

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertFalse($result->report->checks['ledger_balanced']);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'ledger_unbalanced:'),
            ),
        );
    }

    public function test_incorrect_cached_balance_is_detected(): void
    {
        $this->deposit(80_000);

        $this->buyerWallet->forceFill([
            'cached_balance' => 1,
        ])->save();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertFalse($result->report->checks['wallet_balances_match']);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'wallet_cached_mismatch:'),
            ),
        );
    }

    public function test_broken_holds_are_detected(): void
    {
        $this->deposit(100_000);
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 40_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        /** @var Hold $hold */
        $hold = Hold::query()->where('status', HoldStatus::ACTIVE->value)->firstOrFail();

        $hold->forceFill([
            'amount' => 99_999,
        ])->save();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertFalse($result->report->checks['holds_valid']);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'hold_reserved_mismatch:'),
            ),
        );
    }

    public function test_money_conservation_is_verified(): void
    {
        $this->deposit(120_000);

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 50_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();
        $this->postJson('/api/payments/'.$payment->id.'/capture')->assertOk();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertTrue($result->report->checks['money_conserved']);
        $this->assertTrue(
            collect($result->report->discrepancies)->doesntContain(
                static fn (string $item): bool => str_starts_with($item, 'money_conservation:'),
            ),
        );

        $walletAccount = LedgerAccount::query()
            ->where('wallet_id', $this->buyerWallet->id)
            ->firstOrFail();

        LedgerEntry::query()->create([
            'ledger_transaction_id' => LedgerTransaction::query()->latest('id')->firstOrFail()->id,
            'ledger_account_id' => $walletAccount->id,
            'entry_type' => EntryType::DEBIT,
            'amount' => 5_000,
            'currency' => Currency::INR,
        ]);

        $broken = $service->reconcile();

        $this->assertFalse($broken->report->checks['money_conserved']);
        $this->assertTrue(
            collect($broken->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'money_conservation:'),
            ),
        );
    }

    public function test_command_works(): void
    {
        $this->deposit(25_000);

        $exitCode = Artisan::call('ledger:reconcile');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('✓ Ledger Balanced', $output);
        $this->assertStringContainsString('✓ Wallet Balances Match', $output);
        $this->assertStringContainsString('✓ Holds Valid', $output);
        $this->assertStringContainsString('✓ Money Conserved', $output);
        $this->assertStringContainsString('Accounts Checked:', $output);
        $this->assertStringContainsString('Discrepancies Found: 0', $output);
    }

    public function test_scheduler_registers_reconcile_daily(): void
    {
        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        $matched = false;

        foreach ($schedule->events() as $event) {
            $command = $event->command ?? '';

            if (
                str_contains($command, 'ledger:reconcile')
                || str_contains($command, LedgerReconciliationCommand::class)
            ) {
                $this->assertSame('0 0 * * *', $event->expression);
                $matched = true;
                break;
            }
        }

        $this->assertTrue($matched, 'ledger:reconcile is not scheduled daily.');
    }

    private function deposit(int $amount): void
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();
    }
}
