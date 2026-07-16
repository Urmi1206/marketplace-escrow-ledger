<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use App\Enums\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class AuthorizePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'seller_wallet_id' => ['required', 'integer', 'exists:wallets,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', Rule::enum(Currency::class)],
            'expires_in_minutes' => ['sometimes', 'integer', 'min:1', 'max:10080'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'seller_wallet_id.exists' => 'Seller wallet not found.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var User|null $user */
            $user = $this->user();

            if ($user === null) {
                return;
            }

            $buyerWallet = $user->wallet;

            if ($buyerWallet === null) {
                $validator->errors()->add('wallet', 'Buyer wallet not found.');

                return;
            }

            $currency = $this->string('currency')->toString();

            if ($currency !== '' && $currency !== $buyerWallet->currency->value) {
                $validator->errors()->add(
                    'currency',
                    sprintf(
                        'Currency does not match wallet currency (%s).',
                        $buyerWallet->currency->value,
                    ),
                );

                return;
            }

            $sellerWalletId = $this->integer('seller_wallet_id');

            if ($sellerWalletId < 1) {
                return;
            }

            $sellerWallet = Wallet::query()->find($sellerWalletId);

            if ($sellerWallet === null) {
                return;
            }

            if ($sellerWallet->user_id === $user->id) {
                $validator->errors()->add(
                    'seller_wallet_id',
                    'Cannot authorize payment to yourself.',
                );

                return;
            }

            if ($sellerWallet->currency !== $buyerWallet->currency) {
                $validator->errors()->add(
                    'currency',
                    'Buyer and seller wallets must use the same currency.',
                );
            }
        });
    }

    public function money(): Money
    {
        /** @var Currency $currency */
        $currency = $this->enum('currency', Currency::class);

        return new Money(
            amount: $this->integer('amount'),
            currency: $currency,
        );
    }

    public function fee(): Money
    {
        return new Money(0, $this->money()->currency);
    }

    public function sellerWalletId(): int
    {
        return $this->integer('seller_wallet_id');
    }

    public function expiresInMinutes(): int
    {
        return $this->integer('expires_in_minutes', 30);
    }

    public function buyerWallet(): Wallet
    {
        /** @var User $user */
        $user = $this->user();

        /** @var Wallet $wallet */
        $wallet = $user->wallet;

        return $wallet;
    }
}
