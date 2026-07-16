<?php

declare(strict_types=1);

namespace App\Livewire;

use App\DTOs\AuditContext;
use App\DTOs\DepositMoneyDTO;
use App\DTOs\TransferMoneyDTO;
use App\DTOs\WithdrawMoneyDTO;
use App\Enums\Currency;
use App\Enums\EntryType;
use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\InsufficientFundsException;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet as WalletModel;
use App\Services\DepositService;
use App\Services\TransferService;
use App\Services\WalletPageService;
use App\Services\WithdrawService;
use App\ValueObjects\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;
use Throwable;

#[Layout('layouts.app')]
#[Title('Wallet')]
final class Wallet extends Component
{
    use WithPagination;

    public string $paginationTheme = 'bootstrap';

    public bool $loaded = false;

    #[Url(as: 'q', history: true, keep: false)]
    public string $search = '';

    public int $perPage = 10;

    public string $ledgerBalance = '—';

    public string $heldBalance = '—';

    public string $availableBalance = '—';

    public string $currency = '—';

    public string $walletStatus = '—';

    public string $depositAmount = '';

    public string $depositCurrency = '';

    public string $depositDescription = '';

    public ?string $depositSuccessMessage = null;

    public ?string $depositErrorMessage = null;

    public string $withdrawAmount = '';

    public string $withdrawCurrency = '';

    public string $withdrawDescription = '';

    public ?string $withdrawSuccessMessage = null;

    public ?string $withdrawErrorMessage = null;

    public ?int $transferRecipientId = null;

    public string $transferRecipientLabel = '';

    public string $transferRecipientSearch = '';

    public string $transferAmount = '';

    public string $transferCurrency = '';

    public string $transferDescription = '';

    public ?string $transferSuccessMessage = null;

    public ?string $transferErrorMessage = null;

    public function load(WalletPageService $walletPageService): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        $overview = $walletPageService->overview($user);
        $currency = $overview->currency;

        $this->ledgerBalance = $this->formatAmount($overview->ledgerBalance, $currency);
        $this->heldBalance = $this->formatAmount($overview->heldBalance, $currency);
        $this->availableBalance = $this->formatAmount($overview->availableBalance, $currency);
        $this->currency = $currency->value;
        $this->walletStatus = $overview->status->value;

        if ($this->depositCurrency === '' || $this->depositCurrency === '—') {
            $this->depositCurrency = $currency->value;
        }

        if ($this->withdrawCurrency === '' || $this->withdrawCurrency === '—') {
            $this->withdrawCurrency = $currency->value;
        }

        if ($this->transferCurrency === '' || $this->transferCurrency === '—') {
            $this->transferCurrency = $currency->value;
        }

        $this->loaded = true;
    }

    public function refreshWallet(WalletPageService $walletPageService): void
    {
        $this->load($walletPageService);
        $this->resetPage();
    }

    public function openDepositModal(): void
    {
        $this->resetDepositForm();
        $this->depositErrorMessage = null;
        $this->withdrawSuccessMessage = null;
        $this->transferSuccessMessage = null;

        if ($this->currency !== '—') {
            $this->depositCurrency = $this->currency;
        }

        $this->js(<<<'JS'
            const el = document.getElementById('depositModal');
            if (el && window.bootstrap) {
                window.bootstrap.Modal.getOrCreateInstance(el).show();
            }
        JS);
    }

    public function openWithdrawModal(): void
    {
        $this->resetWithdrawForm();
        $this->withdrawErrorMessage = null;
        $this->depositSuccessMessage = null;
        $this->transferSuccessMessage = null;

        if ($this->currency !== '—') {
            $this->withdrawCurrency = $this->currency;
        }

        $this->js(<<<'JS'
            const el = document.getElementById('withdrawModal');
            if (el && window.bootstrap) {
                window.bootstrap.Modal.getOrCreateInstance(el).show();
            }
        JS);
    }

    public function openTransferModal(): void
    {
        $this->resetTransferForm();
        $this->transferErrorMessage = null;
        $this->depositSuccessMessage = null;
        $this->withdrawSuccessMessage = null;

        if ($this->currency !== '—') {
            $this->transferCurrency = $this->currency;
        }

        $this->js(<<<'JS'
            const el = document.getElementById('transferModal');
            if (el && window.bootstrap) {
                window.bootstrap.Modal.getOrCreateInstance(el).show();
            }
        JS);
    }

    public function selectTransferRecipient(int $userId): void
    {
        $actor = Auth::user();

        if (! $actor instanceof User || $actor->wallet === null) {
            return;
        }

        $currency = $actor->wallet->currency;

        /** @var User|null $recipient */
        $recipient = User::query()
            ->whereKey($userId)
            ->where('id', '!=', $actor->id)
            ->whereHas('wallet', function (Builder $query) use ($currency): void {
                $query->where('currency', $currency);
            })
            ->first();

        if ($recipient === null) {
            return;
        }

        $this->transferRecipientId = $recipient->id;
        $this->transferRecipientLabel = sprintf('%s (%s)', $recipient->name, $recipient->email);
        $this->transferRecipientSearch = '';
        $this->resetValidation(['transferRecipientId']);
    }

    public function clearTransferRecipient(): void
    {
        $this->transferRecipientId = null;
        $this->transferRecipientLabel = '';
        $this->transferRecipientSearch = '';
    }

    public function deposit(DepositService $depositService, WalletPageService $walletPageService): void
    {
        $this->depositSuccessMessage = null;
        $this->depositErrorMessage = null;
        $this->withdrawSuccessMessage = null;
        $this->transferSuccessMessage = null;
        $this->validate($this->depositRules(), $this->depositMessages(), $this->depositAttributes());

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'depositAmount' => 'You must be signed in to deposit.',
            ]);
        }

        $wallet = $user->wallet;

        if ($wallet === null) {
            throw ValidationException::withMessages([
                'depositAmount' => 'Wallet not found.',
            ]);
        }

        if ($this->depositCurrency !== $wallet->currency->value) {
            throw ValidationException::withMessages([
                'depositCurrency' => sprintf(
                    'Currency does not match wallet currency (%s).',
                    $wallet->currency->value,
                ),
            ]);
        }

        $currency = Currency::from($this->depositCurrency);
        $amount = (int) $this->depositAmount;

        try {
            $result = $depositService->deposit(
                user: $user,
                dto: new DepositMoneyDTO(
                    walletId: $wallet->id,
                    money: new Money($amount, $currency),
                ),
                auditContext: new AuditContext(
                    requestId: (string) Str::uuid(),
                    traceId: (string) Str::uuid(),
                    ipAddress: request()->ip(),
                    userAgent: request()->userAgent(),
                ),
            );
        } catch (CurrencyMismatchException $exception) {
            throw ValidationException::withMessages([
                'depositCurrency' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Currency mismatch.',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'depositAmount' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Unable to deposit.',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $this->depositErrorMessage = 'Unable to deposit. Please try again.';

            throw ValidationException::withMessages([
                'depositAmount' => 'Unable to deposit. Please try again.',
            ]);
        }

        $formatted = $result->availableBalance->format();
        $note = trim($this->depositDescription);
        $this->depositSuccessMessage = $note !== ''
            ? sprintf('Deposit successful. Available balance: %s. Note: %s', $formatted, $note)
            : sprintf('Deposit successful. Available balance: %s.', $formatted);

        $this->resetDepositForm();
        $this->depositCurrency = $wallet->currency->value;
        $this->refreshWallet($walletPageService);

        $this->js(<<<'JS'
            const modalEl = document.getElementById('depositModal');
            if (modalEl && window.bootstrap) {
                const instance = window.bootstrap.Modal.getInstance(modalEl);
                if (instance) {
                    instance.hide();
                }
            }

            const toastEl = document.getElementById('depositSuccessToast');
            if (toastEl && window.bootstrap) {
                window.bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 4000 }).show();
            }
        JS);
    }

    public function withdraw(WithdrawService $withdrawService, WalletPageService $walletPageService): void
    {
        $this->withdrawSuccessMessage = null;
        $this->withdrawErrorMessage = null;
        $this->depositSuccessMessage = null;
        $this->transferSuccessMessage = null;
        $this->validate($this->withdrawRules(), $this->withdrawMessages(), $this->withdrawAttributes());

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'withdrawAmount' => 'You must be signed in to withdraw.',
            ]);
        }

        $wallet = $user->wallet;

        if ($wallet === null) {
            throw ValidationException::withMessages([
                'withdrawAmount' => 'Wallet not found.',
            ]);
        }

        if ($this->withdrawCurrency !== $wallet->currency->value) {
            throw ValidationException::withMessages([
                'withdrawCurrency' => sprintf(
                    'Currency does not match wallet currency (%s).',
                    $wallet->currency->value,
                ),
            ]);
        }

        $currency = Currency::from($this->withdrawCurrency);
        $amount = (int) $this->withdrawAmount;

        try {
            $result = $withdrawService->withdraw(
                user: $user,
                dto: new WithdrawMoneyDTO(
                    walletId: $wallet->id,
                    money: new Money($amount, $currency),
                ),
                auditContext: new AuditContext(
                    requestId: (string) Str::uuid(),
                    traceId: (string) Str::uuid(),
                    ipAddress: request()->ip(),
                    userAgent: request()->userAgent(),
                ),
            );
        } catch (InsufficientFundsException $exception) {
            throw ValidationException::withMessages([
                'withdrawAmount' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Insufficient available balance.',
            ]);
        } catch (CurrencyMismatchException $exception) {
            throw ValidationException::withMessages([
                'withdrawCurrency' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Currency mismatch.',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'withdrawAmount' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Unable to withdraw.',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $this->withdrawErrorMessage = 'Unable to withdraw. Please try again.';

            throw ValidationException::withMessages([
                'withdrawAmount' => 'Unable to withdraw. Please try again.',
            ]);
        }

        $formatted = $result->availableBalance->format();
        $note = trim($this->withdrawDescription);
        $this->withdrawSuccessMessage = $note !== ''
            ? sprintf('Withdrawal successful. Available balance: %s. Note: %s', $formatted, $note)
            : sprintf('Withdrawal successful. Available balance: %s.', $formatted);

        $this->resetWithdrawForm();
        $this->withdrawCurrency = $wallet->currency->value;
        $this->refreshWallet($walletPageService);

        $this->js(<<<'JS'
            const modalEl = document.getElementById('withdrawModal');
            if (modalEl && window.bootstrap) {
                const instance = window.bootstrap.Modal.getInstance(modalEl);
                if (instance) {
                    instance.hide();
                }
            }

            const toastEl = document.getElementById('withdrawSuccessToast');
            if (toastEl && window.bootstrap) {
                window.bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 4000 }).show();
            }
        JS);
    }

    public function transfer(TransferService $transferService, WalletPageService $walletPageService): void
    {
        $this->transferSuccessMessage = null;
        $this->transferErrorMessage = null;
        $this->depositSuccessMessage = null;
        $this->withdrawSuccessMessage = null;
        $this->validate($this->transferRules(), $this->transferMessages(), $this->transferAttributes());

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'transferRecipientId' => 'You must be signed in to transfer.',
            ]);
        }

        $senderWallet = $user->wallet;

        if ($senderWallet === null) {
            throw ValidationException::withMessages([
                'transferAmount' => 'Sender wallet not found.',
            ]);
        }

        if ($this->transferCurrency !== $senderWallet->currency->value) {
            throw ValidationException::withMessages([
                'transferCurrency' => sprintf(
                    'Currency does not match wallet currency (%s).',
                    $senderWallet->currency->value,
                ),
            ]);
        }

        $recipientId = (int) $this->transferRecipientId;

        if ($recipientId === $user->id) {
            throw ValidationException::withMessages([
                'transferRecipientId' => 'Cannot transfer to yourself.',
            ]);
        }

        /** @var WalletModel|null $recipientWallet */
        $recipientWallet = WalletModel::query()
            ->where('user_id', $recipientId)
            ->first();

        if ($recipientWallet === null) {
            throw ValidationException::withMessages([
                'transferRecipientId' => 'Recipient wallet not found.',
            ]);
        }

        if ($recipientWallet->currency !== $senderWallet->currency) {
            throw ValidationException::withMessages([
                'transferCurrency' => 'Sender and recipient wallets must use the same currency.',
            ]);
        }

        $currency = Currency::from($this->transferCurrency);
        $amount = (int) $this->transferAmount;
        $description = trim($this->transferDescription);
        $description = $description !== '' ? $description : null;

        try {
            $result = $transferService->transfer(
                sender: $user,
                recipientUserId: $recipientId,
                dto: new TransferMoneyDTO(
                    senderWalletId: $senderWallet->id,
                    receiverWalletId: $recipientWallet->id,
                    money: new Money($amount, $currency),
                ),
                auditContext: new AuditContext(
                    requestId: (string) Str::uuid(),
                    traceId: (string) Str::uuid(),
                    ipAddress: request()->ip(),
                    userAgent: request()->userAgent(),
                ),
                description: $description,
            );
        } catch (InsufficientFundsException $exception) {
            throw ValidationException::withMessages([
                'transferAmount' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Insufficient available balance.',
            ]);
        } catch (CurrencyMismatchException $exception) {
            throw ValidationException::withMessages([
                'transferCurrency' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Currency mismatch.',
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'transferRecipientId' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Unable to transfer.',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'transferAmount' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'Unable to transfer.',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $this->transferErrorMessage = 'Unable to transfer. Please try again.';

            throw ValidationException::withMessages([
                'transferAmount' => 'Unable to transfer. Please try again.',
            ]);
        }

        $formatted = $result->availableBalance->format();
        $this->transferSuccessMessage = $description !== null
            ? sprintf('Transfer successful. Available balance: %s. Note: %s', $formatted, $description)
            : sprintf('Transfer successful. Available balance: %s.', $formatted);

        $this->resetTransferForm();
        $this->transferCurrency = $senderWallet->currency->value;
        $this->refreshWallet($walletPageService);

        $this->js(<<<'JS'
            const modalEl = document.getElementById('transferModal');
            if (modalEl && window.bootstrap) {
                const instance = window.bootstrap.Modal.getInstance(modalEl);
                if (instance) {
                    instance.hide();
                }
            }

            const toastEl = document.getElementById('transferSuccessToast');
            if (toastEl && window.bootstrap) {
                window.bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 4000 }).show();
            }
        JS);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingPerPage(): void
    {
        $this->resetPage();
    }

    public function render(WalletPageService $walletPageService): View
    {
        $user = Auth::user();
        $entries = null;

        if ($this->loaded && $user instanceof User) {
            $entries = $this->mapEntries(
                $walletPageService->entries($user, $this->search, $this->perPage),
            );
        }

        return view('livewire.wallet', [
            'entries' => $entries,
            'currencies' => Currency::cases(),
            'transferRecipients' => $this->transferRecipientSuggestions($user),
        ]);
    }

    private function resetDepositForm(): void
    {
        $this->resetValidation([
            'depositAmount',
            'depositCurrency',
            'depositDescription',
        ]);
        $this->depositAmount = '';
        $this->depositDescription = '';
        $this->depositErrorMessage = null;
    }

    private function resetWithdrawForm(): void
    {
        $this->resetValidation([
            'withdrawAmount',
            'withdrawCurrency',
            'withdrawDescription',
        ]);
        $this->withdrawAmount = '';
        $this->withdrawDescription = '';
        $this->withdrawErrorMessage = null;
    }

    private function resetTransferForm(): void
    {
        $this->resetValidation([
            'transferRecipientId',
            'transferAmount',
            'transferCurrency',
            'transferDescription',
        ]);
        $this->transferRecipientId = null;
        $this->transferRecipientLabel = '';
        $this->transferRecipientSearch = '';
        $this->transferAmount = '';
        $this->transferDescription = '';
        $this->transferErrorMessage = null;
    }

    /**
     * @return list<array{id: int, label: string, email: string}>
     */
    private function transferRecipientSuggestions(?User $user): array
    {
        if (! $user instanceof User || $user->wallet === null) {
            return [];
        }

        $currency = $user->wallet->currency;
        $search = trim($this->transferRecipientSearch);

        if ($search === '') {
            return [];
        }

        $query = WalletModel::query()
            ->with('user')
            ->where('user_id', '!=', $user->id)
            ->where('currency', $currency)
            ->whereHas('user', function (Builder $builder) use ($search): void {
                $like = '%'.$this->escapeLike($search).'%';

                $builder->where(function (Builder $inner) use ($like): void {
                    $inner
                        ->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });
            })
            ->orderBy('id')
            ->limit(8);

        return $query->get()
            ->map(static fn (WalletModel $wallet): array => [
                'id' => $wallet->user_id,
                'label' => sprintf('%s (%s)', $wallet->user->name, $wallet->user->email),
                'email' => $wallet->user->email,
            ])
            ->values()
            ->all();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function depositRules(): array
    {
        return [
            'depositAmount' => ['required', 'integer', 'min:1'],
            'depositCurrency' => ['required', 'string', Rule::enum(Currency::class)],
            'depositDescription' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function depositMessages(): array
    {
        return [
            'depositAmount.required' => 'Amount is required.',
            'depositAmount.integer' => 'Amount must be an integer in minor units.',
            'depositAmount.min' => 'Amount must be at least 1 minor unit.',
            'depositCurrency.required' => 'Currency is required.',
            'depositDescription.max' => 'Description may not exceed 255 characters.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function depositAttributes(): array
    {
        return [
            'depositAmount' => 'amount',
            'depositCurrency' => 'currency',
            'depositDescription' => 'description',
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function withdrawRules(): array
    {
        return [
            'withdrawAmount' => ['required', 'integer', 'min:1'],
            'withdrawCurrency' => ['required', 'string', Rule::enum(Currency::class)],
            'withdrawDescription' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function withdrawMessages(): array
    {
        return [
            'withdrawAmount.required' => 'Amount is required.',
            'withdrawAmount.integer' => 'Amount must be an integer in minor units.',
            'withdrawAmount.min' => 'Amount must be at least 1 minor unit.',
            'withdrawCurrency.required' => 'Currency is required.',
            'withdrawDescription.max' => 'Description may not exceed 255 characters.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function withdrawAttributes(): array
    {
        return [
            'withdrawAmount' => 'amount',
            'withdrawCurrency' => 'currency',
            'withdrawDescription' => 'description',
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function transferRules(): array
    {
        /** @var User|null $user */
        $user = Auth::user();

        return [
            'transferRecipientId' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::notIn([$user?->id]),
            ],
            'transferAmount' => ['required', 'integer', 'min:1'],
            'transferCurrency' => ['required', 'string', Rule::enum(Currency::class)],
            'transferDescription' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function transferMessages(): array
    {
        return [
            'transferRecipientId.required' => 'Please select a recipient.',
            'transferRecipientId.exists' => 'Recipient not found.',
            'transferRecipientId.not_in' => 'Cannot transfer to yourself.',
            'transferAmount.required' => 'Amount is required.',
            'transferAmount.integer' => 'Amount must be an integer in minor units.',
            'transferAmount.min' => 'Amount must be at least 1 minor unit.',
            'transferCurrency.required' => 'Currency is required.',
            'transferDescription.max' => 'Description may not exceed 255 characters.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function transferAttributes(): array
    {
        return [
            'transferRecipientId' => 'recipient',
            'transferAmount' => 'amount',
            'transferCurrency' => 'currency',
            'transferDescription' => 'description',
        ];
    }

    public function typeBadgeVariant(string $type): string
    {
        return match ($type) {
            'deposit' => 'success',
            'withdraw' => 'danger',
            'transfer' => 'info',
            'escrow' => 'primary',
            'release' => 'success',
            'refund' => 'warning',
            'reversal' => 'secondary',
            default => 'secondary',
        };
    }

    public function statusBadgeVariant(string $status): string
    {
        return match ($status) {
            'posted' => 'success',
            'pending' => 'warning',
            'reversed' => 'secondary',
            'failed' => 'danger',
            'active' => 'success',
            'suspended' => 'danger',
            default => 'secondary',
        };
    }

    /**
     * @param  LengthAwarePaginator<int, LedgerEntry>  $paginator
     * @return LengthAwarePaginator<int, array{
     *     id: int,
     *     reference: string,
     *     type: string,
     *     description: string|null,
     *     status: string,
     *     formatted_amount: string,
     *     created_at: string
     * }>
     */
    private function mapEntries(LengthAwarePaginator $paginator): LengthAwarePaginator
    {
        $currency = Currency::from($this->currency);
        $timezoneConfig = config('app.timezone');
        $timezone = is_string($timezoneConfig) ? $timezoneConfig : 'UTC';

        $rows = [];

        foreach ($paginator->items() as $entry) {
            $transaction = $entry->ledgerTransaction;
            $signedAmount = $entry->entry_type === EntryType::DEBIT
                ? $entry->amount
                : -$entry->amount;

            $rows[] = [
                'id' => $entry->id,
                'reference' => $transaction->reference,
                'type' => $transaction->transaction_type->value,
                'description' => $transaction->description,
                'status' => $transaction->status->value,
                'formatted_amount' => $this->formatAmount($signedAmount, $currency),
                'created_at' => ($entry->created_at ?? now())->timezone($timezone)->format('Y-m-d H:i'),
            ];
        }

        return new LengthAwarePaginator(
            $rows,
            $paginator->total(),
            $paginator->perPage(),
            $paginator->currentPage(),
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => $paginator->getPageName(),
            ],
        );
    }

    private function formatAmount(int $amount, Currency $currency): string
    {
        return (new Money($amount, $currency))->format();
    }
}
