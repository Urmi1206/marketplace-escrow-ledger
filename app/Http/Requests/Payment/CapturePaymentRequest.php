<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class CapturePaymentRequest extends FormRequest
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

            if ($buyerWallet->user_id !== $user->id) {
                $validator->errors()->add(
                    'payment',
                    'Payment does not belong to the authenticated buyer.',
                );

                return;
            }

            if ($payment->status !== PaymentStatus::AUTHORIZED) {
                $validator->errors()->add(
                    'payment',
                    sprintf(
                        'Only AUTHORIZED payments can be captured. Current status: %s.',
                        $payment->status->value,
                    ),
                );

                return;
            }

            if ($payment->hold_id === null) {
                $validator->errors()->add('hold', 'Payment has no associated hold.');

                return;
            }

            $hold = $payment->hold;

            if ($hold === null) {
                $validator->errors()->add('hold', 'Hold not found.');

                return;
            }

            if ($hold->status !== HoldStatus::ACTIVE) {
                $validator->errors()->add(
                    'hold',
                    sprintf(
                        'Hold must be ACTIVE to capture. Current status: %s.',
                        $hold->status->value,
                    ),
                );

                return;
            }

            if ($hold->expires_at !== null && $hold->expires_at->isPast()) {
                $validator->errors()->add('hold', 'Hold has expired and cannot be captured.');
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
