<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Enums\TransactionStatus;
use App\Models\LedgerTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ReverseTransactionRequest extends FormRequest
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
            $transaction = $this->routeTransaction();

            if ($transaction === null) {
                $validator->errors()->add('transaction', 'Transaction not found.');

                return;
            }

            if ($transaction->status !== TransactionStatus::POSTED) {
                $validator->errors()->add(
                    'transaction',
                    sprintf(
                        'Only posted transactions can be reversed. Current status: %s.',
                        $transaction->status->value,
                    ),
                );

                return;
            }

            if ($transaction->reversals()->exists()) {
                $validator->errors()->add(
                    'transaction',
                    'Transaction has already been reversed.',
                );
            }
        });
    }

    public function transaction(): LedgerTransaction
    {
        /** @var LedgerTransaction $transaction */
        $transaction = $this->routeTransaction();

        return $transaction;
    }

    private function routeTransaction(): ?LedgerTransaction
    {
        $transaction = $this->route('transaction');

        if ($transaction instanceof LedgerTransaction) {
            return $transaction;
        }

        if (is_string($transaction) && ctype_digit($transaction)) {
            return LedgerTransaction::query()->find((int) $transaction);
        }

        return null;
    }
}
