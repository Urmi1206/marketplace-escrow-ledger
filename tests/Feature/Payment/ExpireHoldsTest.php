<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Console\Commands\ExpireHoldsCommand;
use App\Enums\AccountType;
use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletStatus;
use App\Events\PaymentExpired;
use App\Jobs\ExpireHoldJob;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\PaymentExpiredNotification;
use App\Services\ExpireHoldsService;
use App\Services\WalletService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class ExpireHoldsTest extends TestCase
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

    public function test_expired_hold_is_processed(): void
    {
        $payment = $this->authorizePayment(100_000, expiresInMinutes: 30);
        $this->forceHoldExpired($payment);

        $exitCode = Artisan::call('payments:expire-holds');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Expired Holds: 1', $output);
        $this->assertStringContainsString('Expired Payments: 1', $output);

        $payment->refresh();
        $this->assertSame(PaymentStatus::EXPIRED, $payment->status);

        $hold = Hold::query()->whereKey($payment->hold_id)->firstOrFail();
        $this->assertSame(HoldStatus::EXPIRED, $hold->status);
    }

    public function test_future_hold_is_ignored(): void
    {
        $payment = $this->authorizePayment(80_000, expiresInMinutes: 30);

        Artisan::call('payments:expire-holds');
        $output = Artisan::output();

        $this->assertStringContainsString('Expired Holds: 0', $output);
        $this->assertStringContainsString('Expired Payments: 0', $output);

        $payment->refresh();
        $this->assertSame(PaymentStatus::AUTHORIZED, $payment->status);

        $hold = Hold::query()->whereKey($payment->hold_id)->firstOrFail();
        $this->assertSame(HoldStatus::ACTIVE, $hold->status);
    }

    public function test_already_expired_hold_is_ignored(): void
    {
        $payment = $this->authorizePayment(60_000, expiresInMinutes: 30);
        $this->forceHoldExpired($payment);

        Artisan::call('payments:expire-holds');
        $this->assertStringContainsString('Expired Holds: 1', Artisan::output());

        Artisan::call('payments:expire-holds');
        $output = Artisan::output();
        $this->assertStringContainsString('Expired Holds: 0', $output);
        $this->assertStringContainsString('Expired Payments: 0', $output);

        $this->assertSame(
            1,
            Hold::query()->where('status', HoldStatus::EXPIRED->value)->count(),
        );
    }

    public function test_ledger_unchanged_and_available_balance_restored(): void
    {
        $payment = $this->authorizePayment(75_000, expiresInMinutes: 30);
        $this->forceHoldExpired($payment);

        /** @var WalletService $walletService */
        $walletService = $this->app->make(WalletService::class);

        $this->assertSame(75_000, $walletService->getHeldBalance($this->buyerWallet)->amount);
        $this->assertSame(0, $walletService->getAvailableBalance($this->buyerWallet)->amount);

        $entryCountBefore = LedgerEntry::query()->count();
        $ledgerBefore = $walletService->getLedgerBalance($this->buyerWallet)->amount;

        Artisan::call('payments:expire-holds');

        $this->assertSame($entryCountBefore, LedgerEntry::query()->count());
        $this->assertSame($ledgerBefore, $walletService->getLedgerBalance($this->buyerWallet)->amount);
        $this->assertSame(0, $walletService->getHeldBalance($this->buyerWallet)->amount);
        $this->assertSame(75_000, $walletService->getAvailableBalance($this->buyerWallet)->amount);
        $this->assertSame(75_000, $this->buyerWallet->fresh()?->cached_balance);
    }

    public function test_audit_log_is_created(): void
    {
        $payment = $this->authorizePayment(55_000, expiresInMinutes: 30);
        $this->forceHoldExpired($payment);

        Artisan::call('payments:expire-holds');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->buyer->id,
            'actor_id' => $this->buyer->id,
            'action' => 'payment.expire',
            'entity' => 'payment',
            'entity_id' => $payment->id,
        ]);

        $audit = AuditLog::query()->where('action', 'payment.expire')->first();
        $this->assertNotNull($audit);
        $this->assertSame(55_000, $audit->metadata['amount'] ?? null);
        $this->assertTrue($audit->metadata['hold_expired'] ?? false);
        $this->assertTrue($audit->metadata['payment_expired'] ?? false);
    }

    public function test_payment_expired_event_and_notification_are_dispatched(): void
    {
        Event::fake([PaymentExpired::class]);

        $payment = $this->authorizePayment(45_000, expiresInMinutes: 30);
        $this->forceHoldExpired($payment);

        Artisan::call('payments:expire-holds');

        Event::assertDispatched(PaymentExpired::class, function (PaymentExpired $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->payment->status === PaymentStatus::EXPIRED
                && $event->hold->status === HoldStatus::EXPIRED
                && $event->amount->amount === 45_000
                && $event->heldBalance->amount === 0
                && $event->availableBalance->amount === 45_000;
        });
    }

    public function test_payment_expired_notification_is_queued(): void
    {
        Notification::fake();

        $payment = $this->authorizePayment(45_000, expiresInMinutes: 30);
        $this->forceHoldExpired($payment);

        Artisan::call('payments:expire-holds');

        Notification::assertSentTo($this->buyer, PaymentExpiredNotification::class);
    }

    public function test_scheduler_registers_expire_holds_every_minute(): void
    {
        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        $matched = false;

        foreach ($schedule->events() as $event) {
            $command = $event->command ?? '';
            $description = $event->description ?? '';

            if (
                str_contains($command, 'payments:expire-holds')
                || str_contains($command, ExpireHoldsCommand::class)
                || str_contains($description, 'payments:expire-holds')
            ) {
                $this->assertSame('* * * * *', $event->expression);
                $matched = true;
                break;
            }
        }

        $this->assertTrue($matched, 'payments:expire-holds is not scheduled every minute.');
    }

    public function test_concurrent_expiration_is_safe(): void
    {
        $payment = $this->authorizePayment(70_000, expiresInMinutes: 30);
        $this->forceHoldExpired($payment);

        /** @var ExpireHoldsService $service */
        $service = $this->app->make(ExpireHoldsService::class);

        /** @var int $holdId */
        $holdId = (int) $payment->hold_id;

        $first = $service->expireHold($holdId);
        $second = $service->expireHold($holdId);

        $this->assertTrue($first->holdExpired);
        $this->assertTrue($first->paymentExpired);
        $this->assertFalse($second->holdExpired);
        $this->assertFalse($second->paymentExpired);

        ExpireHoldJob::dispatchSync($holdId);

        $this->assertSame(
            1,
            Hold::query()->where('status', HoldStatus::EXPIRED->value)->count(),
        );
        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()?->status);
    }

    private function authorizePayment(int $amount, int $expiresInMinutes = 30): Payment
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
            'expires_in_minutes' => $expiresInMinutes,
        ])->assertOk();

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        return $payment;
    }

    private function forceHoldExpired(Payment $payment): void
    {
        $expiredAt = now()->subMinute();

        Hold::query()
            ->whereKey($payment->hold_id)
            ->update(['expires_at' => $expiredAt]);

        $payment->forceFill([
            'expires_at' => $expiredAt,
        ])->save();
    }
}
