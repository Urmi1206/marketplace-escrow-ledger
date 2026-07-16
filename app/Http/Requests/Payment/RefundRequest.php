<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use App\ValueObjects\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class RefundRequest extends FormRequest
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
                    'Only the buyer or seller may refund this payment.',
                );

                return;
            }

            if (
                $payment->status !== PaymentStatus::CAPTURED
                && $payment->status !== PaymentStatus::PARTIALLY_REFUNDED
            ) {
                $validator->errors()->add(
                    'payment',
                    sprintf(
                        'Payment cannot be refunded in status: %s.',
                        $payment->status->value,
                    ),
                );

                return;
            }

            $amount = $this->integer('amount');
            $remaining = $payment->amount - $payment->refunded_amount;

            if ($amount > $remaining) {
                $validator->errors()->add(
                    'amount',
                    sprintf(
                        'Refund amount exceeds remaining refundable amount (%d).',
                        $remaining,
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

    public function money(): Money
    {
        $payment = $this->payment();

        return new Money(
            amount: $this->integer('amount'),
            currency: $payment->currency,
        );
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
