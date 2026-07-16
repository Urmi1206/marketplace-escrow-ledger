<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\DTOs\AuthorizePaymentDTO;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\DepositMoneyDTO;
use App\Enums\Currency;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Payments\Index as PaymentsIndex;
use App\Livewire\Payments\Show as PaymentShow;
use App\Models\AuditLog;
use App\Models\Hold;
use App\Models\Payment;
use App\Services\CapturePaymentService;
use App\Services\DepositService;
use App\Services\HoldService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesFinancialActors;
use Tests\Support\AuditContextFactory;
use Tests\TestCase;

final class PaymentsPageTest extends TestCase
{
    use CreatesFinancialActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFinancialActors(Currency::INR);
    }

    public function test_payments_page_tabs_and_search(): void
    {
        Payment::query()->create([
            'reference' => 'pay-auth-1',
            'amount' => 25_000,
            'fee' => 0,
            'net_amount' => 25_000,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::AUTHORIZED,
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
        ]);

        Payment::query()->create([
            'reference' => 'pay-captured-1',
            'amount' => 40_000,
            'fee' => 2_000,
            'net_amount' => 38_000,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::CAPTURED,
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
            'captured_at' => now(),
        ]);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentsIndex::class)
            ->assertSet('tab', 'authorized')
            ->assertSee('pay-auth-1')
            ->assertDontSee('pay-captured-1')
            ->call('setTab', 'captured')
            ->assertSee('pay-captured-1')
            ->set('search', 'pay-captured-1')
            ->assertSee('pay-captured-1');
    }

    public function test_payment_details_page_is_read_only_and_scoped(): void
    {
        /** @var Payment $payment */
        $payment = Payment::query()->create([
            'reference' => 'pay-details-1',
            'amount' => 50_000,
            'fee' => 2_500,
            'net_amount' => 47_500,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::AUTHORIZED,
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
            'expires_at' => now()->addMinutes(30),
        ]);

        /** @var Hold $hold */
        $hold = Hold::query()->create([
            'wallet_id' => $this->primaryWallet->id,
            'payment_id' => $payment->id,
            'amount' => 50_000,
            'status' => HoldStatus::ACTIVE,
            'expires_at' => now()->addMinutes(30),
        ]);

        $payment->forceFill(['hold_id' => $hold->id])->save();

        AuditLog::query()->create([
            'user_id' => $this->primaryUser->id,
            'request_id' => 'req-1',
            'trace_id' => 'trace-1',
            'actor_id' => $this->primaryUser->id,
            'action' => 'payment.authorize',
            'entity' => 'payment',
            'entity_id' => $payment->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'metadata' => [
                'payment_reference' => $payment->reference,
                'hold_id' => $hold->id,
                'amount' => 50_000,
            ],
        ]);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentShow::class, ['payment' => $payment])
            ->assertSee('Payment Details')
            ->assertSee('pay-details-1')
            ->assertSee($this->primaryUser->name)
            ->assertSee($this->secondaryUser->name)
            ->assertSee('INR 500.00')
            ->assertSee('INR 25.00')
            ->assertSee('INR 475.00')
            ->assertSee('Status Timeline')
            ->assertSee('AUTHORIZED')
            ->assertSee('CAPTURED')
            ->assertSee('RELEASED')
            ->assertSee('REFUNDED')
            ->assertSee('REVERSED')
            ->assertSee('Transaction References')
            ->assertSee('Buyer')
            ->assertSee('Seller')
            ->assertSee('Amount')
            ->assertSee('Fee')
            ->assertSee('Ledger Transactions')
            ->assertSee('Audit Logs')
            ->assertSee('payment.authorize');

        $this->actingAs($this->primaryUser)
            ->get(route('payments.show', $payment))
            ->assertOk();
    }

    public function test_payment_details_timeline_highlights_completed_steps_and_references(): void
    {
        /** @var Payment $payment */
        $payment = Payment::query()->create([
            'reference' => 'pay-timeline-1',
            'amount' => 80_000,
            'fee' => 4_000,
            'net_amount' => 76_000,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::RELEASED,
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
            'captured_at' => now()->subHours(2),
            'released_at' => now()->subHour(),
        ]);

        AuditLog::query()->create([
            'user_id' => $this->primaryUser->id,
            'request_id' => 'req-capture-1',
            'trace_id' => 'trace-capture-1',
            'actor_id' => $this->primaryUser->id,
            'action' => 'payment.capture',
            'entity' => 'payment',
            'entity_id' => $payment->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'metadata' => [
                'transaction_reference' => 'txn-capture-ref-1',
            ],
        ]);

        AuditLog::query()->create([
            'user_id' => $this->secondaryUser->id,
            'request_id' => 'req-release-1',
            'trace_id' => 'trace-release-1',
            'actor_id' => $this->secondaryUser->id,
            'action' => 'payment.release',
            'entity' => 'payment',
            'entity_id' => $payment->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'metadata' => [
                'transaction_reference' => 'txn-release-ref-1',
            ],
        ]);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentShow::class, ['payment' => $payment])
            ->assertSee('AUTHORIZED')
            ->assertSee('CAPTURED')
            ->assertSee('RELEASED')
            ->assertSee('REFUNDED')
            ->assertSee('REVERSED')
            ->assertSee('txn-capture-ref-1')
            ->assertSee('txn-release-ref-1')
            ->assertSeeHtml('payment-timeline-item--completed')
            ->assertSeeHtml('payment-timeline-item--skipped');
    }

    public function test_authorized_payment_shows_capture_and_void_for_buyer(): void
    {
        $payment = $this->authorizePayment(20_000);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentsIndex::class)
            ->assertSee('Capture')
            ->assertSee('Void')
            ->assertSee($payment->reference);

        Livewire::actingAs($this->secondaryUser)
            ->test(PaymentsIndex::class)
            ->assertDontSeeHtml("openConfirm('capture'")
            ->assertDontSeeHtml("openConfirm('void'")
            ->assertSee('Details');
    }

    public function test_buyer_can_capture_payment_from_list(): void
    {
        $payment = $this->authorizePayment(25_000);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentsIndex::class)
            ->call('openConfirm', 'capture', $payment->id)
            ->assertSet('confirmAction', 'capture')
            ->assertSet('confirmPaymentId', $payment->id)
            ->call('executeConfirmed')
            ->assertHasNoErrors()
            ->assertSet('actionSuccessMessage', 'Payment '.$payment->reference.' captured successfully.');

        $this->assertSame(PaymentStatus::CAPTURED, $payment->fresh()?->status);
    }

    public function test_buyer_can_void_payment_from_list(): void
    {
        $payment = $this->authorizePayment(18_000);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentsIndex::class)
            ->call('openConfirm', 'void', $payment->id)
            ->call('executeConfirmed')
            ->assertHasNoErrors()
            ->assertSet('actionSuccessMessage', 'Payment '.$payment->reference.' voided successfully.')
            ->call('setTab', 'voided')
            ->assertSee($payment->reference);

        $this->assertSame(PaymentStatus::VOIDED, $payment->fresh()?->status);
    }

    public function test_participant_can_release_captured_payment_from_list(): void
    {
        $payment = $this->capturePayment(30_000);

        Livewire::actingAs($this->secondaryUser)
            ->test(PaymentsIndex::class)
            ->call('setTab', 'captured')
            ->assertSee('Release')
            ->assertSee('Refund')
            ->call('openConfirm', 'release', $payment->id)
            ->call('executeConfirmed')
            ->assertHasNoErrors()
            ->assertSet('actionSuccessMessage', 'Payment '.$payment->reference.' released successfully.')
            ->call('setTab', 'released')
            ->assertSee($payment->reference);

        $this->assertSame(PaymentStatus::RELEASED, $payment->fresh()?->status);
    }

    public function test_participant_can_refund_captured_payment_from_list(): void
    {
        $payment = $this->capturePayment(40_000);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentsIndex::class)
            ->call('setTab', 'captured')
            ->call('openConfirm', 'refund', $payment->id)
            ->assertSet('refundAmount', '40000')
            ->call('executeConfirmed')
            ->assertHasNoErrors()
            ->assertSet('actionSuccessMessage', 'Payment '.$payment->reference.' refunded successfully.')
            ->call('setTab', 'refunded')
            ->assertSee($payment->reference);

        $this->assertSame(PaymentStatus::REFUNDED, $payment->fresh()?->status);
    }

    public function test_terminal_statuses_show_details_only(): void
    {
        Payment::query()->create([
            'reference' => 'pay-released-1',
            'amount' => 10_000,
            'fee' => 0,
            'net_amount' => 10_000,
            'refunded_amount' => 0,
            'currency' => Currency::INR,
            'status' => PaymentStatus::RELEASED,
            'buyer_wallet_id' => $this->primaryWallet->id,
            'seller_wallet_id' => $this->secondaryWallet->id,
            'captured_at' => now()->subHour(),
            'released_at' => now(),
        ]);

        Livewire::actingAs($this->primaryUser)
            ->test(PaymentsIndex::class)
            ->call('setTab', 'released')
            ->assertSee('Details')
            ->assertDontSeeHtml('wire:click="openConfirm(\'release\'')
            ->assertDontSeeHtml('wire:click="openConfirm(\'refund\'')
            ->assertDontSeeHtml('wire:click="openConfirm(\'capture\'')
            ->assertDontSeeHtml('wire:click="openConfirm(\'void\'');
    }

    private function authorizePayment(int $amount): Payment
    {
        /** @var DepositService $depositService */
        $depositService = $this->app->make(DepositService::class);
        /** @var HoldService $holdService */
        $holdService = $this->app->make(HoldService::class);

        $depositService->deposit(
            $this->primaryUser,
            new DepositMoneyDTO($this->primaryWallet->id, new Money($amount, Currency::INR)),
            AuditContextFactory::make(),
        );

        $holdService->authorize(
            $this->primaryUser,
            new AuthorizePaymentDTO(
                buyerWalletId: $this->primaryWallet->id,
                sellerWalletId: $this->secondaryWallet->id,
                money: new Money($amount, Currency::INR),
                fee: new Money(0, Currency::INR),
            ),
            AuditContextFactory::make(),
            30,
        );

        /** @var Payment $payment */
        $payment = Payment::query()->latest('id')->firstOrFail();

        return $payment;
    }

    private function capturePayment(int $amount): Payment
    {
        $payment = $this->authorizePayment($amount);

        /** @var CapturePaymentService $captureService */
        $captureService = $this->app->make(CapturePaymentService::class);
        $captureService->capture(
            $this->primaryUser,
            new CapturePaymentDTO(paymentId: $payment->id),
            AuditContextFactory::make(),
        );

        return $payment->fresh() ?? $payment;
    }
}
