<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Enums\Currency;
use App\Livewire\Statements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class StatementsPageTest extends TestCase
{
    use CreatesFinancialActors;
    use RefreshDatabase;
    use WithIdempotencyKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFinancialActors(Currency::INR);
        Carbon::setTestNow(Carbon::parse('2026-07-16 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_statements_page_loads_balances_and_transactions_from_service(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 50_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 10_000,
            'currency' => 'INR',
        ])->assertOk();

        Livewire::actingAs($this->primaryUser)
            ->test(Statements::class)
            ->set('from', '2026-07-01')
            ->set('to', '2026-07-31')
            ->assertSee('Opening Balance')
            ->assertSee('Closing Balance')
            ->assertSee('Held Balance')
            ->assertSee('Available Balance')
            ->assertSee('Running Balance')
            ->assertSee('INR 400.00')
            ->assertSee('deposit')
            ->assertSee('withdraw')
            ->assertSeeHtml('Export');
    }

    public function test_statements_page_search_filters_visible_rows(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 20_000,
            'currency' => 'INR',
        ])->assertOk();

        $this->postJson('/api/wallet/withdraw', [
            'amount' => 5_000,
            'currency' => 'INR',
        ])->assertOk();

        Livewire::actingAs($this->primaryUser)
            ->test(Statements::class)
            ->set('from', '2026-07-01')
            ->set('to', '2026-07-31')
            ->set('search', 'deposit')
            ->assertSee('deposit')
            ->assertDontSee('>withdraw<', false);
    }
}
