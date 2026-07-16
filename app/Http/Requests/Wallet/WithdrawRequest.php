<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\Enums\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\ValueObjects\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class WithdrawRequest extends FormRequest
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
            'amount' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', Rule::enum(Currency::class)],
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

            $wallet = $user->wallet;

            if ($wallet === null) {
                $validator->errors()->add('wallet', 'Wallet not found.');

                return;
            }

            $currency = $this->string('currency')->toString();

            if ($currency !== '' && $currency !== $wallet->currency->value) {
                $validator->errors()->add(
                    'currency',
                    sprintf(
                        'Currency does not match wallet currency (%s).',
                        $wallet->currency->value,
                    ),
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

    public function wallet(): Wallet
    {
        /** @var User $user */
        $user = $this->user();

        /** @var Wallet $wallet */
        $wallet = $user->wallet;

        return $wallet;
    }
}
