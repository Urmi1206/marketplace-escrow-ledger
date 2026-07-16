<div wire:init="load">
    <x-page-header
        title="Dashboard"
        subtitle="Overview of wallet health and payment activity."
    >
        <x-slot:actions>
            <button
                type="button"
                class="btn btn-outline-secondary btn-sm"
                wire:click="refreshDashboard"
                wire:loading.attr="disabled"
                wire:target="load,refreshDashboard"
            >
                <span wire:loading.remove wire:target="load,refreshDashboard">
                    <i class="bi bi-arrow-clockwise me-1"></i> Refresh
                </span>
                <span wire:loading wire:target="load,refreshDashboard">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Loading
                </span>
            </button>
            <a href="{{ route('wallet') }}" class="btn btn-primary btn-sm">
                <i class="bi bi-wallet2 me-1"></i> Open Wallet
            </a>
        </x-slot:actions>
    </x-page-header>

    <x-loading-inline target="load,refreshDashboard" message="Updating dashboard…" />

    @if (! $loaded)
        <x-skeleton-stats :count="9" class="mb-3" />

        <div class="row g-3">
            <div class="col-lg-8">
                <div class="app-card p-4">
                    <x-skeleton :lines="4" />
                </div>
            </div>
            <div class="col-lg-4">
                <div class="app-card p-4">
                    <x-skeleton :lines="4" />
                </div>
            </div>
        </div>
    @else
        <div class="row g-3 mb-3" wire:loading.class="opacity-50" wire:target="refreshDashboard">
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Wallet Balance"
                    :value="$walletBalance"
                    icon="bi-cash-stack"
                    hint="Ledger balance"
                    variant="primary"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Held Balance"
                    :value="$heldBalance"
                    icon="bi-lock"
                    hint="Active authorizations"
                    variant="warning"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Available Balance"
                    :value="$availableBalance"
                    icon="bi-unlock"
                    hint="Ledger minus holds"
                    variant="success"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Total Deposits"
                    :value="$totalDeposits"
                    icon="bi-plus-circle"
                    hint="Posted deposit volume"
                    variant="success"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Total Withdrawals"
                    :value="$totalWithdrawals"
                    icon="bi-dash-circle"
                    hint="Posted withdrawal volume"
                    variant="danger"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Total Transfers"
                    :value="$totalTransfers"
                    icon="bi-arrow-left-right"
                    hint="Posted transfer volume"
                    variant="info"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Pending Holds"
                    :value="(string) $pendingHolds"
                    icon="bi-hourglass-split"
                    hint="Active hold count"
                    variant="warning"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Captured Payments"
                    :value="(string) $capturedPayments"
                    icon="bi-credit-card"
                    hint="In escrow"
                    variant="primary"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl-4">
                <x-stat-card
                    label="Released Payments"
                    :value="(string) $releasedPayments"
                    icon="bi-check2-circle"
                    hint="Released to seller"
                    variant="success"
                />
            </div>
        </div>

        <div class="row g-3" wire:loading.class="opacity-50" wire:target="refreshDashboard">
            <div class="col-lg-8">
                <x-card title="Recent activity" subtitle="Latest ledger movements on your wallet.">
                    <x-table hover>
                        <x-slot:head>
                            <tr>
                                <th>Reference</th>
                                <th>Type</th>
                                <th>Status</th>
                                <th>When</th>
                                <th class="text-end">Amount</th>
                            </tr>
                        </x-slot:head>

                        @forelse ($recentActivity as $item)
                            <tr wire:key="activity-{{ $item['reference'] }}-{{ $loop->index }}">
                                <td class="font-monospace small">{{ $item['reference'] }}</td>
                                <td>
                                    <x-badge :variant="$this->typeBadgeVariant($item['type'])">
                                        {{ str_replace('_', ' ', $item['type']) }}
                                    </x-badge>
                                </td>
                                <td>
                                    <x-badge :variant="$this->statusBadgeVariant($item['status'])">
                                        {{ $item['status'] }}
                                    </x-badge>
                                </td>
                                <td class="text-muted small text-nowrap">{{ $item['created_at'] }}</td>
                                <td class="text-end font-monospace small">{{ $item['amount'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="p-0">
                                    <x-empty-state
                                        icon="bi-activity"
                                        title="No recent activity"
                                        message="Deposits, withdrawals, and payments will appear here."
                                    />
                                </td>
                            </tr>
                        @endforelse
                    </x-table>
                </x-card>
            </div>
            <div class="col-lg-4">
                <x-card title="Quick links" subtitle="Navigate key workflows.">
                    <div class="d-grid gap-2">
                        <a href="{{ route('payments.authorize') }}" class="btn btn-outline-primary btn-sm text-start">
                            <i class="bi bi-shield-lock me-2"></i> Authorize Payment
                        </a>
                        <a href="{{ route('statements') }}" class="btn btn-outline-secondary btn-sm text-start">
                            <i class="bi bi-receipt me-2"></i> View Statements
                        </a>
                        <a href="{{ route('payments.refunds') }}" class="btn btn-outline-secondary btn-sm text-start">
                            <i class="bi bi-arrow-counterclockwise me-2"></i> Refunds
                        </a>
                        <a href="{{ route('wallet') }}" class="btn btn-outline-secondary btn-sm text-start">
                            <i class="bi bi-wallet2 me-2"></i> Wallet
                        </a>
                    </div>
                </x-card>
            </div>
        </div>
    @endif
</div>
