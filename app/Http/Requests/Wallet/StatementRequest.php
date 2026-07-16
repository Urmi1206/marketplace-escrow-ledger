<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\DTOs\StatementQueryDTO;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

final class StatementRequest extends FormRequest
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
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'wallet_id' => ['prohibited'],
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

            if ($user->wallet === null) {
                $validator->errors()->add('wallet', 'Wallet not found.');
            }
        });
    }

    public function wallet(): Wallet
    {
        /** @var User $user */
        $user = $this->user();

        /** @var Wallet $wallet */
        $wallet = $user->wallet;

        return $wallet;
    }

    public function statementQuery(): StatementQueryDTO
    {
        /** @var Carbon $from */
        $from = Carbon::parse($this->string('from')->toString())->startOfDay();
        /** @var Carbon $to */
        $to = Carbon::parse($this->string('to')->toString())->endOfDay();

        return new StatementQueryDTO(
            from: $from,
            to: $to,
            perPage: $this->integer('per_page', 15),
            page: $this->integer('page', 1),
        );
    }
}
