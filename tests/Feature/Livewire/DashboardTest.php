<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Enums\Currency;
use App\Enums\PaymentStatus;
use App\Livewire\Dashboard;
use App\Models\Payment;
use App\Services\DashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class DashboardTest extends TestCase
{
    use CreatesFinancialActors;
    use RefreshDatabase;
    use WithIdempotencyKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_dashboard_service_aggregates_balances_volumes_and_counts(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 100_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 10_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/transfer', [
            'recipient_id' => $this->secondaryUser->id,
            'amount' => 15_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/payments/authorize', [
            'seller_wallet_id' => $this->secondaryWallet->id,
            'amount' => 20_000,
            'currency' => 'INR',
            'expires_in_minutes' => 30,
        ])->assertOk();

        Payment::query()->create([
            'reference' => 'pay-captured',
            'amount' => 5_000,
            'fee' => 0,
            'net_amount' => 5_000,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::CAPTURED,
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
        ]);

        Payment::query()->create([
            'reference' => 'pay-released',
            'amount' => 7_000,
            'fee' => 0,
            'net_amount' => 7_000,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::RELEASED,
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
        ]);

        /** @var DashboardService $service */
        $service = $this->app->make(DashboardService::class);
        $result = $service->forUser($this->primaryUser);

        $this->assertSame(Currency::INR, $result->currency);
        $this->assertSame(75_000, $result->walletBalance);
        $this->assertSame(20_000, $result->heldBalance);
        $this->assertSame(55_000, $result->availableBalance);
        $this->assertSame(100_000, $result->totalDeposits);
        $this->assertSame(10_000, $result->totalWithdrawals);
        $this->assertSame(15_000, $result->totalTransfers);
        $this->assertSame(1, $result->pendingHolds);
        $this->assertSame(1, $result->capturedPayments);
        $this->assertSame(1, $result->releasedPayments);
        $this->assertNotEmpty($result->recentActivity);
    }

    public function test_dashboard_livewire_page_loads_metrics(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 50_000,
            'currency' => 'INR',
        ])->assertOk();

        Livewire::actingAs($this->primaryUser)
            ->test(Dashboard::class)
            ->call('load')
            ->assertSet('loaded', true)
            ->assertSet('walletBalance', 'INR 500.00')
            ->assertSet('availableBalance', 'INR 500.00')
            ->assertSet('heldBalance', 'INR 0.00')
            ->assertSet('totalDeposits', 'INR 500.00')
            ->assertSet('pendingHolds', 0)
            ->assertSee('Recent activity')
            ->assertSee('INR 500.00');
    }
}
