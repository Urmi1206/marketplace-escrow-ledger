<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Enums\Currency;
use App\Models\User;
use App\Services\DashboardService;
use App\ValueObjects\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Dashboard')]
final class Dashboard extends Component
{
    public bool $loaded = false;

    public string $currency = '';

    public string $walletBalance = '—';

    public string $heldBalance = '—';

    public string $availableBalance = '—';

    public string $totalDeposits = '—';

    public string $totalWithdrawals = '—';

    public string $totalTransfers = '—';

    public int $pendingHolds = 0;

    public int $capturedPayments = 0;

    public int $releasedPayments = 0;

    /**
     * @var list<array{
     *     reference: string,
     *     type: string,
     *     status: string,
     *     amount: string,
     *     created_at: string
     * }>
     */
    public array $recentActivity = [];

    public function load(DashboardService $dashboardService): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        $result = $dashboardService->forUser($user);
        $currency = $result->currency;

        $this->currency = $currency->value;
        $this->walletBalance = $this->formatAmount($result->walletBalance, $currency);
        $this->heldBalance = $this->formatAmount($result->heldBalance, $currency);
        $this->availableBalance = $this->formatAmount($result->availableBalance, $currency);
        $this->totalDeposits = $this->formatAmount($result->totalDeposits, $currency);
        $this->totalWithdrawals = $this->formatAmount($result->totalWithdrawals, $currency);
        $this->totalTransfers = $this->formatAmount($result->totalTransfers, $currency);
        $this->pendingHolds = $result->pendingHolds;
        $this->capturedPayments = $result->capturedPayments;
        $this->releasedPayments = $result->releasedPayments;

        $activity = [];
        $timezoneConfig = config('app.timezone');
        $timezone = is_string($timezoneConfig) ? $timezoneConfig : 'UTC';

        foreach ($result->recentActivity as $item) {
            $activity[] = [
                'reference' => $item->reference,
                'type' => $item->type,
                'status' => $item->status,
                'amount' => $item->formattedAmount,
                'created_at' => $item->createdAt->timezone($timezone)->format('Y-m-d H:i'),
            ];
        }

        $this->recentActivity = $activity;
        $this->loaded = true;
    }

    public function refreshDashboard(DashboardService $dashboardService): void
    {
        $this->load($dashboardService);
    }

    public function render(): View
    {
        return view('livewire.dashboard');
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
            default => 'secondary',
        };
    }

    private function formatAmount(int $amount, Currency $currency): string
    {
        return (new Money($amount, $currency))->format();
    }
}
