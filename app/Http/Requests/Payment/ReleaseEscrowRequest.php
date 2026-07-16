<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ReleaseEscrowRequest extends FormRequest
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
        return [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var User|null $user */
            $user = $this->user();

            if ($user === null) {
                return;
            }

            $payment = $this->routePayment();

            if ($payment === null) {
                $validator->errors()->add('payment', 'Payment not found.');

                return;
            }

            $buyerWallet = $payment->buyerWallet;
            $sellerWallet = $payment->sellerWallet;

            if ($user->id !== $buyerWallet->user_id && $user->id !== $sellerWallet->user_id) {
                $validator->errors()->add(
                    'payment',
                    'Only the buyer or seller may release this payment.',
                );

                return;
            }

            if ($payment->status !== PaymentStatus::CAPTURED) {
                $validator->errors()->add(
                    'payment',
                    sprintf(
                        'Only CAPTURED payments can be released. Current status: %s.',
                        $payment->status->value,
                    ),
                );
            }
        });
    }

    public function payment(): Payment
    {
        /** @var Payment $payment */
        $payment = $this->routePayment();

        return $payment;
    }

    private function routePayment(): ?Payment
    {
        $payment = $this->route('payment');

        if ($payment instanceof Payment) {
            return $payment;
        }

        if (is_string($payment) && ctype_digit($payment)) {
            return Payment::query()->find((int) $payment);
        }

        return null;
    }
}
