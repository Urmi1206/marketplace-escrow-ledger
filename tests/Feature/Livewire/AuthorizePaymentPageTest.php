<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Payments\Authorize;
use App\Models\Hold;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Concerns\WithIdempotencyKey;
use Tests\TestCase;

final class AuthorizePaymentPageTest extends TestCase
{
    use CreatesFinancialActors;
    use RefreshDatabase;
    use WithIdempotencyKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_authorize_payment_page_validates_and_authorizes(): void
    {
        Sanctum::actingAs($this->primaryUser);

        $this->postJson('/api/wallet/deposit', [
            'amount' => 100_000,
            'currency' => 'INR',
        ])->assertOk();

        Livewire::actingAs($this->primaryUser)
            ->test(Authorize::class)
            ->assertSet('currency', 'INR')
            ->call('authorizePayment')
            ->assertHasErrors(['seller_wallet_id', 'amount'])
            ->set('seller_wallet_id', $this->secondaryWallet->id)
            ->set('amount', '25000')
            ->set('currency', 'INR')
            ->set('expires_in_minutes', 45)
            ->call('authorizePayment')
            ->assertHasNoErrors()
            ->assertSet('successMessage', 'Payment authorized successfully.')
            ->assertNotSet('successPaymentReference', null)
            ->assertNotSet('successHoldReference', null);

        $this->assertDatabaseHas('payments', [
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
            'amount' => 25_000,
            'status' => PaymentStatus::AUTHORIZED->value,
        ]);

        $this->assertSame(1, Hold::query()->where('status', HoldStatus::ACTIVE)->count());
        $this->assertSame(1, Payment::query()->where('status', PaymentStatus::AUTHORIZED)->count());
    }

    public function test_authorize_payment_page_rejects_insufficient_funds(): void
    {
        Livewire::actingAs($this->primaryUser)
            ->test(Authorize::class)
            ->set('seller_wallet_id', $this->secondaryWallet->id)
            ->set('amount', '5000')
            ->set('currency', 'INR')
            ->call('authorizePayment')
            ->assertHasErrors(['amount']);
    }
}
