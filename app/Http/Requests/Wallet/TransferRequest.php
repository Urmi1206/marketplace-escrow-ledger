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

final class TransferRequest extends FormRequest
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
        /** @var User|null $user */
        $user = $this->user();

        return [
            'recipient_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::notIn([$user?->id]),
            ],
            'amount' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', Rule::enum(Currency::class)],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'recipient_id.not_in' => 'Cannot transfer to yourself.',
            'recipient_id.exists' => 'Recipient not found.',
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

            $senderWallet = $user->wallet;

            if ($senderWallet === null) {
                $validator->errors()->add('wallet', 'Sender wallet not found.');

                return;
            }

            $currency = $this->string('currency')->toString();

            if ($currency !== '' && $currency !== $senderWallet->currency->value) {
                $validator->errors()->add(
                    'currency',
                    sprintf(
                        'Currency does not match wallet currency (%s).',
                        $senderWallet->currency->value,
                    ),
                );

                return;
            }

            $recipientId = $this->integer('recipient_id');

            if ($recipientId < 1) {
                return;
            }

            $recipientWallet = Wallet::query()
                ->where('user_id', $recipientId)
                ->first();

            if ($recipientWallet === null) {
                $validator->errors()->add('recipient_id', 'Recipient wallet not found.');

                return;
            }

            if ($recipientWallet->currency !== $senderWallet->currency) {
                $validator->errors()->add(
                    'currency',
                    'Sender and recipient wallets must use the same currency.',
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

    public function recipientId(): int
    {
        return $this->integer('recipient_id');
    }

    public function description(): ?string
    {
        $description = $this->string('description')->toString();

        return $description !== '' ? $description : null;
    }

    public function senderWallet(): Wallet
    {
        /** @var User $user */
        $user = $this->user();

        /** @var Wallet $wallet */
        $wallet = $user->wallet;

        return $wallet;
    }

    public function recipientWallet(): Wallet
    {
        /** @var Wallet $wallet */
        $wallet = Wallet::query()
            ->where('user_id', $this->recipientId())
            ->firstOrFail();

        return $wallet;
    }
}
