<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletStatus;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

/**
 * Reconciliation discrepancy paths not covered by LedgerReconciliationTest.
 */
final class ReconciliationOrphanDetectionTest extends TestCase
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

        $this->buyerWallet = $this->createWallet($this->buyer);
        $this->sellerWallet = $this->createWallet($this->seller);
    }

    public function test_orphan_ledger_entry_is_detected(): void
    {
        $this->deposit(20_000);

        /** @var LedgerEntry $entry */
        $entry = LedgerEntry::query()->latest('id')->firstOrFail();
        $missingTransactionId = $entry->ledger_transaction_id + 9_999;

        Schema::disableForeignKeyConstraints();
        $entry->forceFill([
            'ledger_transaction_id' => $missingTransactionId,
        ])->save();
        Schema::enableForeignKeyConstraints();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertFalse($result->report->checks['no_orphan_entries']);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'orphan_entry:'),
            ),
        );
    }

    public function test_orphan_payment_missing_hold_is_detected(): void
    {
        $this->deposit(30_000);
        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 15_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();
        $holdId = (int) $payment->hold_id;

        Schema::disableForeignKeyConstraints();
        Hold::query()->whereKey($holdId)->delete();
        Schema::enableForeignKeyConstraints();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertFalse($result->report->checks['no_orphan_payments']);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'orphan_payment:')
                    && str_contains($item, 'missing hold'),
            ),
        );
    }

    public function test_authorized_payment_without_hold_id_is_warned(): void
    {
        $this->deposit(25_000);
        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 10_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();
        $payment->forceFill(['hold_id' => null])->save();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertTrue(
            collect($result->report->warnings)->contains(
                static fn (string $item): bool => str_starts_with($item, 'orphan_payment:')
                    && str_contains($item, 'has no hold_id'),
            ),
        );
    }

    public function test_missing_ledger_account_is_detected(): void
    {
        $userWithoutAccount = User::factory()->create();

        /** @var Wallet $orphanWallet */
        $orphanWallet = Wallet::query()->create([
            'user_id' => $userWithoutAccount->id,
            'currency' => Currency::INR,
            'cached_balance' => 0,
            'status' => WalletStatus::ACTIVE,
        ]);

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertFalse($result->report->checks['wallet_balances_match']);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'missing_ledger_account:')
                    && str_contains($item, (string) $orphanWallet->id),
            ),
        );
    }

    public function test_hold_over_reserved_is_detected(): void
    {
        $this->deposit(10_000);

        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'buyer_wallet_id' => $this->buyerWallet->id,
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 50_000,
            'fee' => 0,
            'net_amount' => 50_000,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::AUTHORIZED,
            'expires_at' => now()->addHour(),
        ]);

        /** @var Hold $hold */
        $hold = Hold::query()->create([
            'wallet_id' => $this->buyerWallet->id,
            'payment_id' => $payment->id,
            'amount' => 50_000,
            'status' => HoldStatus::ACTIVE,
            'expires_at' => now()->addHour(),
        ]);

        $payment->forceFill([
            'hold_id' => $hold->id,
        ])->save();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'hold_over_reserved:'),
            ),
        );
    }

    public function test_hold_invalid_amount_is_detected(): void
    {
        $this->deposit(40_000);
        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->sellerWallet->id,
            'amount' => 20_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        /** @var Hold $hold */
        $hold = Hold::query()->where('status', HoldStatus::ACTIVE->value)->firstOrFail();
        $hold->forceFill(['amount' => 0])->save();

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile();

        $this->assertFalse($result->passed);
        $this->assertFalse($result->report->checks['holds_valid']);
        $this->assertTrue(
            collect($result->report->discrepancies)->contains(
                static fn (string $item): bool => str_starts_with($item, 'hold_invalid_amount:'),
            ),
        );
    }

    public function test_command_fails_when_discrepancies_exist(): void
    {
        $this->deposit(15_000);

        $this->buyerWallet->forceFill([
            'cached_balance' => 1,
        ])->save();

        $exitCode = Artisan::call('ledger:reconcile');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('✗ Wallet Balances Match', $output);
        $this->assertStringContainsString('Discrepancies:', $output);
    }

    public function test_reconcile_without_persisting_report(): void
    {
        $this->deposit(12_000);

        /** @var ReconciliationService $service */
        $service = $this->app->make(ReconciliationService::class);
        $result = $service->reconcile(persistReport: false);

        $this->assertTrue($result->passed);
        $this->assertNull($result->report->reportPath);
    }

    private function deposit(int $amount): void
    {
        Sanctum::actingAs($this->buyer);

        $this->postJson('/api/wallet/deposit', [
            'amount' => $amount,
            'currency' => 'INR',
        ])->assertOk();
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
