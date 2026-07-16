<?php

declare(strict_types=1);

namespace App\Livewire\Payments;

use App\DTOs\AuditContext;
use App\DTOs\AuthorizePaymentDTO;
use App\Enums\Currency;
use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\InsufficientFundsException;
use App\Models\User;
use App\Models\Wallet;
use App\Services\HoldService;
use App\ValueObjects\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;
use Throwable;

#[Layout('layouts.app')]
#[Title('Authorize Payment')]
final class Authorize extends Component
{
    public ?int $seller_wallet_id = null;

    public string $amount = '';

    public string $currency = '';

    public int $expires_in_minutes = 30;

    public ?string $successMessage = null;

    public ?string $successPaymentReference = null;

    public ?string $successHoldReference = null;

    public ?string $successAvailableBalance = null;

    public function mount(): void
    {
        $user = Auth::user();

        if ($user instanceof User && $user->wallet !== null) {
            $this->currency = $user->wallet->currency->value;
        } else {
            $this->currency = Currency::INR->value;
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function rules(): array
    {
        return [
            'seller_wallet_id' => ['required', 'integer', 'exists:wallets,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', Rule::enum(Currency::class)],
            'expires_in_minutes' => ['required', 'integer', 'min:1', 'max:10080'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'seller_wallet_id.required' => 'Please select a seller.',
            'seller_wallet_id.exists' => 'Seller wallet not found.',
            'amount.required' => 'Amount is required.',
            'amount.integer' => 'Amount must be an integer in minor units.',
            'amount.min' => 'Amount must be at least 1 minor unit.',
            'expires_in_minutes.min' => 'Expiration must be at least 1 minute.',
            'expires_in_minutes.max' => 'Expiration may not exceed 7 days (10080 minutes).',
        ];
    }

    public function authorizePayment(HoldService $holdService): void
    {
        $this->resetSuccess();
        $this->validate();

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'seller_wallet_id' => 'You must be signed in to authorize a payment.',
            ]);
        }

        $buyerWallet = $user->wallet;

        if ($buyerWallet === null) {
            throw ValidationException::withMessages([
                'amount' => 'Buyer wallet not found.',
            ]);
        }

        if ($this->currency !== $buyerWallet->currency->value) {
            throw ValidationException::withMessages([
                'currency' => sprintf(
                    'Currency does not match wallet currency (%s).',
                    $buyerWallet->currency->value,
                ),
            ]);
        }

        /** @var Wallet|null $sellerWallet */
        $sellerWallet = Wallet::query()->find($this->seller_wallet_id);

        if ($sellerWallet === null) {
            throw ValidationException::withMessages([
                'seller_wallet_id' => 'Seller wallet not found.',
            ]);
        }

        if ($sellerWallet->user_id === $user->id) {
            throw ValidationException::withMessages([
                'seller_wallet_id' => 'Cannot authorize payment to yourself.',
            ]);
        }

        if ($sellerWallet->currency !== $buyerWallet->currency) {
            throw ValidationException::withMessages([
                'currency' => 'Buyer and seller wallets must use the same currency.',
            ]);
        }

        $currency = Currency::from($this->currency);
        $amount = (int) $this->amount;

        try {
            $result = $holdService->authorize(
                buyer: $user,
                dto: new AuthorizePaymentDTO(
                    buyerWalletId: $buyerWallet->id,
                    sellerWalletId: $sellerWallet->id,
                    money: new Money($amount, $currency),
                    fee: new Money(0, $currency),
                ),
                auditContext: new AuditContext(
                    requestId: (string) Str::uuid(),
                    traceId: (string) Str::uuid(),
                    ipAddress: request()->ip(),
                    userAgent: request()->userAgent(),
                ),
                expiresInMinutes: $this->expires_in_minutes,
            );
        } catch (InsufficientFundsException $exception) {
            throw ValidationException::withMessages([
                'amount' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Insufficient available balance.',
            ]);
        } catch (CurrencyMismatchException $exception) {
            throw ValidationException::withMessages([
                'currency' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Currency mismatch.',
            ]);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'seller_wallet_id' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Unable to authorize payment.',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'amount' => 'Unable to authorize payment. Please try again.',
            ]);
        }

        $this->successMessage = 'Payment authorized successfully.';
        $this->successPaymentReference = $result->paymentReference;
        $this->successHoldReference = $result->holdReference;
        $this->successAvailableBalance = $result->availableBalance->format();

        $this->reset(['amount', 'seller_wallet_id']);
        $this->expires_in_minutes = 30;
        $this->currency = $buyerWallet->currency->value;
    }

    public function render(): View
    {
        $user = Auth::user();
        $buyerWallet = $user instanceof User ? $user->wallet : null;

        $sellers = [];

        if ($buyerWallet !== null) {
            $sellers = Wallet::query()
                ->with('user')
                ->where('user_id', '!=', $buyerWallet->user_id)
                ->where('currency', $buyerWallet->currency)
                ->orderBy('id')
                ->get()
                ->map(static fn (Wallet $wallet): array => [
                    'id' => $wallet->id,
                    'label' => sprintf(
                        '%s (%s) — wallet #%d',
                        $wallet->user->name,
                        $wallet->user->email,
                        $wallet->id,
                    ),
                ])
                ->all();
        }

        return view('livewire.payments.authorize', [
            'buyerWallet' => $buyerWallet,
            'sellers' => $sellers,
            'currencies' => Currency::cases(),
        ]);
    }

    private function resetSuccess(): void
    {
        $this->successMessage = null;
        $this->successPaymentReference = null;
        $this->successHoldReference = null;
        $this->successAvailableBalance = null;
    }
}
