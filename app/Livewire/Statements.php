<?php

declare(strict_types=1);

namespace App\Livewire;

use App\DTOs\StatementLineDTO;
use App\DTOs\StatementQueryDTO;
use App\Enums\Currency;
use App\Models\User;
use App\Services\StatementService;
use App\ValueObjects\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Statements')]
final class Statements extends Component
{
    use WithPagination;

    public string $paginationTheme = 'bootstrap';

    #[Url(history: true, keep: false)]
    public string $from = '';

    #[Url(history: true, keep: false)]
    public string $to = '';

    #[Url(as: 'q', history: true, keep: false)]
    public string $search = '';

    public int $perPage = 15;

    public function mount(): void
    {
        if ($this->from === '') {
            $this->from = now()->startOfMonth()->toDateString();
        }

        if ($this->to === '') {
            $this->to = now()->toDateString();
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingPerPage(): void
    {
        $this->resetPage();
    }

    public function updatingFrom(): void
    {
        $this->resetPage();
    }

    public function updatingTo(): void
    {
        $this->resetPage();
    }

    public function applyFilters(): void
    {
        $this->resetPage();
    }

    public function render(StatementService $statementService): View
    {
        $user = Auth::user();

        if (! $user instanceof User || $user->wallet === null) {
            return view('livewire.statements', $this->emptyViewData(
                error: 'Wallet not found for the authenticated user.',
            ));
        }

        if ($this->from === '' || $this->to === '') {
            return view('livewire.statements', $this->emptyViewData(
                error: 'Select a valid From and To date.',
            ));
        }

        try {
            $from = Carbon::parse($this->from)->startOfDay();
            $to = Carbon::parse($this->to)->endOfDay();
        } catch (\Throwable) {
            return view('livewire.statements', $this->emptyViewData(
                error: 'Invalid date range.',
            ));
        }

        if ($from->greaterThan($to)) {
            return view('livewire.statements', $this->emptyViewData(
                error: 'To must be on or after From.',
            ));
        }

        $perPage = max(1, min($this->perPage, 100));
        $currency = $user->wallet->currency;
        $page = $this->resolvePage();

        $result = $statementService->generate(
            $user,
            new StatementQueryDTO(
                from: $from,
                to: $to,
                perPage: $perPage,
                page: $page,
            ),
        );

        $runningAmount = $result->closingBalance;

        if ($result->transactions !== []) {
            $runningAmount = $result->transactions[array_key_last($result->transactions)]->runningBalance;
        }

        return view('livewire.statements', [
            'loaded' => true,
            'error' => null,
            'currency' => $currency->value,
            'openingBalance' => $this->formatAmount($result->openingBalance, $currency),
            'closingBalance' => $this->formatAmount($result->closingBalance, $currency),
            'heldBalance' => $this->formatAmount($result->heldBalance, $currency),
            'availableBalance' => $this->formatAmount($result->availableBalance, $currency),
            'runningBalance' => $this->formatAmount($runningAmount, $currency),
            'transactions' => $this->mapTransactions($result->transactions, $result->pagination, $currency),
        ]);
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

    /**
     * @return array{
     *     loaded: bool,
     *     error: string|null,
     *     currency: string,
     *     openingBalance: string,
     *     closingBalance: string,
     *     heldBalance: string,
     *     availableBalance: string,
     *     runningBalance: string,
     *     transactions: null
     * }
     */
    private function emptyViewData(?string $error = null): array
    {
        return [
            'loaded' => false,
            'error' => $error,
            'currency' => '—',
            'openingBalance' => '—',
            'closingBalance' => '—',
            'heldBalance' => '—',
            'availableBalance' => '—',
            'runningBalance' => '—',
            'transactions' => null,
        ];
    }

    /**
     * @param  list<StatementLineDTO>  $lines
     * @param  array{
     *     current_page: int,
     *     per_page: int,
     *     total: int,
     *     last_page: int,
     *     from: int|null,
     *     to: int|null
     * }  $pagination
     * @return LengthAwarePaginator<int, array{
     *     reference: string,
     *     type: string,
     *     description: string|null,
     *     amount: string,
     *     running_balance: string,
     *     created_at: string
     * }>
     */
    private function mapTransactions(array $lines, array $pagination, Currency $currency): LengthAwarePaginator
    {
        $timezoneConfig = config('app.timezone');
        $timezone = is_string($timezoneConfig) ? $timezoneConfig : 'UTC';
        $term = mb_strtolower(trim($this->search));

        $rows = [];

        foreach ($lines as $line) {
            if ($term !== '' && ! $this->lineMatchesSearch($line, $term)) {
                continue;
            }

            $rows[] = [
                'reference' => $line->reference,
                'type' => $line->type,
                'description' => $line->description,
                'amount' => $this->formatAmount($line->amount, $currency),
                'running_balance' => $this->formatAmount($line->runningBalance, $currency),
                'created_at' => $line->createdAt->timezone($timezone)->format('Y-m-d H:i'),
            ];
        }

        return new LengthAwarePaginator(
            $rows,
            $pagination['total'],
            $pagination['per_page'],
            $pagination['current_page'],
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
            ],
        );
    }

    private function lineMatchesSearch(StatementLineDTO $line, string $term): bool
    {
        $haystacks = [
            mb_strtolower($line->reference),
            mb_strtolower($line->type),
            mb_strtolower((string) $line->description),
        ];

        foreach ($haystacks as $haystack) {
            if (str_contains($haystack, $term)) {
                return true;
            }
        }

        return false;
    }

    private function resolvePage(): int
    {
        $page = $this->getPage();

        if (is_int($page)) {
            return max(1, $page);
        }

        if (is_string($page) && ctype_digit($page)) {
            return max(1, (int) $page);
        }

        return 1;
    }

    private function formatAmount(int $amount, Currency $currency): string
    {
        return (new Money($amount, $currency))->format();
    }
}
