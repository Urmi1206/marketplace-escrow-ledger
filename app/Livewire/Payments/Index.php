<?php

declare(strict_types=1);

namespace App\Livewire\Payments;

use App\DTOs\AuditContext;
use App\DTOs\CapturePaymentDTO;
use App\DTOs\RefundPaymentDTO;
use App\DTOs\ReleaseEscrowDTO;
use App\DTOs\VoidAuthorizationDTO;
use App\Enums\Currency;
use App\Enums\PaymentStatus;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidPaymentStateException;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Models\Payment;
use App\Models\User;
use App\Services\CapturePaymentService;
use App\Services\RefundService;
use App\Services\ReleaseEscrowService;
use App\Services\VoidAuthorizationService;
use App\ValueObjects\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;
use Throwable;

#[Layout('layouts.app')]
#[Title('Payments')]
final class Index extends Component
{
    use WithPagination;

    public string $paginationTheme = 'bootstrap';

    #[Url(history: true, keep: false)]
    public string $tab = 'authorized';

    #[Url(as: 'q', history: true, keep: false)]
    public string $search = '';

    public int $perPage = 15;

    public ?string $confirmAction = null;

    public ?int $confirmPaymentId = null;

    public string $confirmReference = '';

    public string $confirmAmountLabel = '';

    public string $refundAmount = '';

    public ?string $actionSuccessMessage = null;

    public ?string $actionErrorMessage = null;

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingPerPage(): void
    {
        $this->resetPage();
    }

    public function updatingTab(): void
    {
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        if (! array_key_exists($tab, $this->tabs())) {
            return;
        }

        $this->tab = $tab;
        $this->resetPage();
    }

    public function openConfirm(string $action, int $paymentId): void
    {
        $this->actionErrorMessage = null;

        if (! in_array($action, ['capture', 'void', 'release', 'refund'], true)) {
            return;
        }

        $user = Auth::user();

        if (! $user instanceof User || $user->wallet === null) {
            $this->actionErrorMessage = 'You must be signed in with a wallet.';

            return;
        }

        $payment = $this->findScopedPayment($paymentId, $user->wallet->id);

        if ($payment === null) {
            $this->actionErrorMessage = 'Payment not found.';

            return;
        }

        $this->confirmAction = $action;
        $this->confirmPaymentId = $payment->id;
        $this->confirmReference = (string) ($payment->reference ?? '#'.$payment->id);
        $this->confirmAmountLabel = $this->formatAmount($payment->amount, $payment->currency);

        $remaining = max(0, $payment->amount - $payment->refunded_amount);
        $this->refundAmount = $action === 'refund' ? (string) $remaining : '';

        $this->resetValidation();

        $this->js(<<<'JS'
            const el = document.getElementById('paymentActionConfirmModal');
            if (el && window.bootstrap) {
                window.bootstrap.Modal.getOrCreateInstance(el).show();
            }
        JS);
    }

    public function executeConfirmed(
        CapturePaymentService $capturePaymentService,
        VoidAuthorizationService $voidAuthorizationService,
        ReleaseEscrowService $releaseEscrowService,
        RefundService $refundService,
    ): void {
        $this->actionSuccessMessage = null;
        $this->actionErrorMessage = null;

        $action = $this->confirmAction;
        $paymentId = $this->confirmPaymentId;

        if ($action === null || $paymentId === null) {
            $this->actionErrorMessage = 'No payment action selected.';

            return;
        }

        if ($action === 'refund') {
            $this->validate([
                'refundAmount' => ['required', 'integer', 'min:1'],
            ], [
                'refundAmount.required' => 'Refund amount is required.',
                'refundAmount.integer' => 'Refund amount must be an integer in minor units.',
                'refundAmount.min' => 'Refund amount must be at least 1 minor unit.',
            ], [
                'refundAmount' => 'amount',
            ]);
        }

        $user = Auth::user();

        if (! $user instanceof User || $user->wallet === null) {
            throw ValidationException::withMessages([
                'confirmPaymentId' => 'You must be signed in with a wallet.',
            ]);
        }

        $payment = $this->findScopedPayment($paymentId, $user->wallet->id);

        if ($payment === null) {
            throw ValidationException::withMessages([
                'confirmPaymentId' => 'Payment not found.',
            ]);
        }

        $audit = new AuditContext(
            requestId: (string) Str::uuid(),
            traceId: (string) Str::uuid(),
            ipAddress: request()->ip(),
            userAgent: request()->userAgent(),
        );

        try {
            $message = match ($action) {
                'capture' => $this->runCapture($capturePaymentService, $user, $payment, $audit),
                'void' => $this->runVoid($voidAuthorizationService, $user, $payment, $audit),
                'release' => $this->runRelease($releaseEscrowService, $user, $payment, $audit),
                'refund' => $this->runRefund($refundService, $user, $payment, $audit),
                default => throw ValidationException::withMessages([
                    'confirmPaymentId' => 'Unsupported payment action.',
                ]),
            };
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (UnauthorizedWalletAccessException|InvalidPaymentStateException|InsufficientFundsException|RuntimeException $exception) {
            $error = $exception->getMessage() !== ''
                ? $exception->getMessage()
                : 'Unable to complete payment action.';

            $this->actionErrorMessage = $error;

            throw ValidationException::withMessages([
                $action === 'refund' ? 'refundAmount' : 'confirmPaymentId' => $error,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $this->actionErrorMessage = 'Unable to complete payment action. Please try again.';

            throw ValidationException::withMessages([
                'confirmPaymentId' => 'Unable to complete payment action. Please try again.',
            ]);
        }

        $this->actionSuccessMessage = $message;
        $this->resetConfirmState();
        $this->resetPage();

        $this->js(<<<'JS'
            const modalEl = document.getElementById('paymentActionConfirmModal');
            if (modalEl && window.bootstrap) {
                const instance = window.bootstrap.Modal.getInstance(modalEl);
                if (instance) {
                    instance.hide();
                }
            }

            const toastEl = document.getElementById('paymentActionSuccessToast');
            if (toastEl && window.bootstrap) {
                window.bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 4000 }).show();
            }
        JS);
    }

    public function render(): View
    {
        $user = Auth::user();
        $payments = null;
        /** @var array<string, int> $tabCounts */
        $tabCounts = array_fill_keys(array_keys($this->tabs()), 0);

        if ($user instanceof User && $user->wallet !== null) {
            $walletId = $user->wallet->id;
            $tabCounts = $this->tabCounts($walletId);
            $payments = $this->paymentsForTab($walletId);
        }

        return view('livewire.payments.index', [
            'payments' => $payments,
            'tabs' => $this->tabs(),
            'tabCounts' => $tabCounts,
            'confirmActionLabel' => $this->confirmActionLabel(),
        ]);
    }

    public function statusBadgeVariant(string $status): string
    {
        return match ($status) {
            PaymentStatus::AUTHORIZED->value => 'warning',
            PaymentStatus::CAPTURED->value => 'primary',
            PaymentStatus::RELEASED->value => 'success',
            PaymentStatus::REFUNDED->value,
            PaymentStatus::PARTIALLY_REFUNDED->value => 'info',
            PaymentStatus::VOIDED->value => 'secondary',
            PaymentStatus::EXPIRED->value => 'dark',
            PaymentStatus::FAILED->value => 'danger',
            PaymentStatus::REVERSED->value => 'secondary',
            default => 'secondary',
        };
    }

    private function runCapture(
        CapturePaymentService $service,
        User $user,
        Payment $payment,
        AuditContext $audit,
    ): string {
        $service->capture(
            buyer: $user,
            dto: new CapturePaymentDTO(paymentId: $payment->id),
            auditContext: $audit,
        );

        return sprintf('Payment %s captured successfully.', $this->confirmReference);
    }

    private function runVoid(
        VoidAuthorizationService $service,
        User $user,
        Payment $payment,
        AuditContext $audit,
    ): string {
        $service->void(
            buyer: $user,
            dto: new VoidAuthorizationDTO(paymentId: $payment->id),
            auditContext: $audit,
        );

        return sprintf('Payment %s voided successfully.', $this->confirmReference);
    }

    private function runRelease(
        ReleaseEscrowService $service,
        User $user,
        Payment $payment,
        AuditContext $audit,
    ): string {
        $service->release(
            actor: $user,
            dto: new ReleaseEscrowDTO(paymentId: $payment->id),
            auditContext: $audit,
        );

        return sprintf('Payment %s released successfully.', $this->confirmReference);
    }

    private function runRefund(
        RefundService $service,
        User $user,
        Payment $payment,
        AuditContext $audit,
    ): string {
        $amount = (int) $this->refundAmount;

        $service->refund(
            actor: $user,
            dto: new RefundPaymentDTO(
                paymentId: $payment->id,
                money: new Money($amount, $payment->currency),
            ),
            auditContext: $audit,
        );

        return sprintf('Payment %s refunded successfully.', $this->confirmReference);
    }

    private function findScopedPayment(int $paymentId, int $walletId): ?Payment
    {
        /** @var Payment|null $payment */
        $payment = Payment::query()
            ->whereKey($paymentId)
            ->where(function (Builder $query) use ($walletId): void {
                $query
                    ->where('buyer_wallet_id', $walletId)
                    ->orWhere('seller_wallet_id', $walletId);
            })
            ->first();

        return $payment;
    }

    private function resetConfirmState(): void
    {
        $this->confirmAction = null;
        $this->confirmPaymentId = null;
        $this->confirmReference = '';
        $this->confirmAmountLabel = '';
        $this->refundAmount = '';
        $this->resetValidation();
    }

    private function confirmActionLabel(): string
    {
        return match ($this->confirmAction) {
            'capture' => 'Capture',
            'void' => 'Void',
            'release' => 'Release',
            'refund' => 'Refund',
            default => 'Confirm',
        };
    }

    /**
     * @return array<string, array{label: string, statuses: list<PaymentStatus>}>
     */
    private function tabs(): array
    {
        return [
            'authorized' => [
                'label' => 'Authorized',
                'statuses' => [PaymentStatus::AUTHORIZED],
            ],
            'captured' => [
                'label' => 'Captured',
                'statuses' => [PaymentStatus::CAPTURED],
            ],
            'released' => [
                'label' => 'Released',
                'statuses' => [PaymentStatus::RELEASED],
            ],
            'refunded' => [
                'label' => 'Refunded',
                'statuses' => [PaymentStatus::REFUNDED, PaymentStatus::PARTIALLY_REFUNDED],
            ],
            'voided' => [
                'label' => 'Voided',
                'statuses' => [PaymentStatus::VOIDED],
            ],
            'expired' => [
                'label' => 'Expired',
                'statuses' => [PaymentStatus::EXPIRED],
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function tabCounts(int $walletId): array
    {
        $counts = array_fill_keys(array_keys($this->tabs()), 0);

        /** @var list<\stdClass> $rows */
        $rows = Payment::query()
            ->where(function (Builder $query) use ($walletId): void {
                $query
                    ->where('buyer_wallet_id', $walletId)
                    ->orWhere('seller_wallet_id', $walletId);
            })
            ->toBase()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->get()
            ->all();

        foreach ($rows as $row) {
            $statusValue = $this->toString($row->status);
            $aggregate = $this->toInt($row->aggregate);

            foreach ($this->tabs() as $key => $tab) {
                foreach ($tab['statuses'] as $status) {
                    if ($status->value === $statusValue) {
                        $counts[$key] += $aggregate;
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * @return LengthAwarePaginator<int, array{
     *     id: int,
     *     reference: string,
     *     status: string,
     *     amount: string,
     *     buyer: string,
     *     seller: string,
     *     created_at: string,
     *     is_buyer: bool,
     *     can_capture: bool,
     *     can_void: bool,
     *     can_release: bool,
     *     can_refund: bool
     * }>
     */
    private function paymentsForTab(int $walletId): LengthAwarePaginator
    {
        $tabs = $this->tabs();
        $tabKey = array_key_exists($this->tab, $tabs) ? $this->tab : 'authorized';
        $statuses = $tabs[$tabKey]['statuses'];

        $query = Payment::query()
            ->with(['buyerWallet.user', 'sellerWallet.user'])
            ->where(function (Builder $builder) use ($walletId): void {
                $builder
                    ->where('buyer_wallet_id', $walletId)
                    ->orWhere('seller_wallet_id', $walletId);
            })
            ->whereIn('status', $statuses)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applySearch($query);

        /** @var LengthAwarePaginator<int, Payment> $paginator */
        $paginator = $query->paginate(max(1, min($this->perPage, 100)));

        $timezoneConfig = config('app.timezone');
        $timezone = is_string($timezoneConfig) ? $timezoneConfig : 'UTC';

        $rows = [];

        foreach ($paginator->items() as $payment) {
            $isBuyer = $payment->buyer_wallet_id === $walletId;
            $isParticipant = $isBuyer || $payment->seller_wallet_id === $walletId;
            $status = $payment->status;

            $rows[] = [
                'id' => $payment->id,
                'reference' => (string) ($payment->reference ?? '—'),
                'status' => $status->value,
                'amount' => $this->formatAmount($payment->amount, $payment->currency),
                'buyer' => $payment->buyerWallet->user->name,
                'seller' => $payment->sellerWallet->user->name,
                'created_at' => ($payment->created_at ?? now())->timezone($timezone)->format('Y-m-d H:i'),
                'is_buyer' => $isBuyer,
                'can_capture' => $isBuyer && $status === PaymentStatus::AUTHORIZED,
                'can_void' => $isBuyer && $status === PaymentStatus::AUTHORIZED,
                'can_release' => $isParticipant && $status === PaymentStatus::CAPTURED,
                'can_refund' => $isParticipant && (
                    $status === PaymentStatus::CAPTURED
                    || $status === PaymentStatus::PARTIALLY_REFUNDED
                ),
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

    /**
     * @param  Builder<Payment>  $query
     */
    private function applySearch(Builder $query): void
    {
        $term = trim($this->search);

        if ($term === '') {
            return;
        }

        $like = '%'.$this->escapeLike($term).'%';

        $query->where(function (Builder $builder) use ($like, $term): void {
            $builder
                ->where('reference', 'like', $like)
                ->orWhere('status', 'like', $like)
                ->orWhereHas('buyerWallet.user', function (Builder $userQuery) use ($like): void {
                    $userQuery
                        ->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like);
                })
                ->orWhereHas('sellerWallet.user', function (Builder $userQuery) use ($like): void {
                    $userQuery
                        ->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });

            if (ctype_digit($term)) {
                $builder->orWhere('id', (int) $term);
            }
        });
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function formatAmount(int $amount, Currency $currency): string
    {
        return (new Money($amount, $currency))->format();
    }

    private function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }

    private function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }
}
