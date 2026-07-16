<div>
    <x-page-header
        title="Statements"
        subtitle="Ledger statement for your wallet over a date range."
    >
        <x-slot:actions>
            <button type="button" class="btn btn-outline-secondary btn-sm" disabled title="Export coming soon">
                <i class="bi bi-download me-1"></i> Export
            </button>
            <button
                type="button"
                class="btn btn-primary btn-sm"
                wire:click="applyFilters"
                wire:loading.attr="disabled"
            >
                <span wire:loading.remove wire:target="applyFilters,from,to,search,perPage,gotoPage,nextPage,previousPage">
                    <i class="bi bi-funnel me-1"></i> Apply
                </span>
                <span wire:loading wire:target="applyFilters,from,to,search,perPage,gotoPage,nextPage,previousPage">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Loading
                </span>
            </button>
        </x-slot:actions>
    </x-page-header>

    <x-loading-inline
        target="applyFilters,from,to,search,perPage,gotoPage,nextPage,previousPage"
        message="Updating statement…"
    />

    @if ($error)
        <x-alert type="danger" :dismissible="false" :message="$error" />
    @endif

    <x-card title="Filters" subtitle="Powered by the wallet statement API.">
        <div class="row g-3 align-items-end">
            <div class="col-12 col-sm-6 col-lg-3">
                <label for="statement-from" class="form-label">From</label>
                <input
                    id="statement-from"
                    type="date"
                    class="form-control"
                    wire:model.live="from"
                >
                @error('from')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <label for="statement-to" class="form-label">To</label>
                <input
                    id="statement-to"
                    type="date"
                    class="form-control"
                    wire:model.live="to"
                >
                @error('to')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <label for="statement-search" class="form-label">Search</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input
                        id="statement-search"
                        type="search"
                        class="form-control"
                        placeholder="Reference, type, description"
                        wire:model.live.debounce.300ms="search"
                    >
                </div>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <label for="statement-per-page" class="form-label">Per page</label>
                <select id="statement-per-page" class="form-select" wire:model.live="perPage">
                    <option value="15">15</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                </select>
            </div>
        </div>
    </x-card>

    <div class="row g-3 mb-3" wire:loading.class="opacity-50" wire:target="applyFilters,from,to,perPage,gotoPage,nextPage,previousPage">
        <div class="col-12 col-sm-6 col-xl">
            <x-stat-card
                label="Opening Balance"
                :value="$openingBalance"
                icon="bi-door-open"
                hint="Before selected range"
                variant="secondary"
            />
        </div>
        <div class="col-12 col-sm-6 col-xl">
            <x-stat-card
                label="Closing Balance"
                :value="$closingBalance"
                icon="bi-door-closed"
                hint="End of selected range"
                variant="primary"
            />
        </div>
        <div class="col-12 col-sm-6 col-xl">
            <x-stat-card
                label="Held Balance"
                :value="$heldBalance"
                icon="bi-lock"
                hint="Active holds now"
                variant="warning"
            />
        </div>
        <div class="col-12 col-sm-6 col-xl">
            <x-stat-card
                label="Available Balance"
                :value="$availableBalance"
                icon="bi-unlock"
                hint="Ledger minus holds"
                variant="success"
            />
        </div>
        <div class="col-12 col-sm-6 col-xl">
            <x-stat-card
                label="Running Balance"
                :value="$runningBalance"
                icon="bi-graph-up"
                hint="Latest on this page"
                variant="info"
            />
        </div>
    </div>

    <x-card title="Transactions" subtitle="Statement lines with running balance.">
        <div wire:loading.class="opacity-50" wire:target="applyFilters,from,to,search,perPage,gotoPage,nextPage,previousPage">
            <x-table hover>
                <x-slot:head>
                    <tr>
                        <th>Reference</th>
                        <th>Type</th>
                        <th class="d-none d-md-table-cell">Description</th>
                        <th class="text-end">Amount</th>
                        <th class="text-end">Running</th>
                        <th class="d-none d-lg-table-cell">When</th>
                    </tr>
                </x-slot:head>

                @forelse ($transactions ?? [] as $line)
                    <tr wire:key="statement-{{ $line['reference'] }}-{{ $loop->index }}">
                        <td class="font-monospace small">{{ $line['reference'] }}</td>
                        <td>
                            <x-badge :variant="$this->typeBadgeVariant($line['type'])">
                                {{ str_replace('_', ' ', $line['type']) }}
                            </x-badge>
                        </td>
                        <td class="d-none d-md-table-cell small text-muted">
                            {{ $line['description'] ?: '—' }}
                        </td>
                        <td class="text-end font-monospace small">{{ $line['amount'] }}</td>
                        <td class="text-end font-monospace small fw-semibold">{{ $line['running_balance'] }}</td>
                        <td class="d-none d-lg-table-cell text-muted small text-nowrap">{{ $line['created_at'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="p-0">
                            <x-empty-state
                                icon="bi-receipt"
                                :title="$search !== '' ? 'No matches on this page' : 'No transactions in range'"
                                :message="$search !== '' ? 'Clear search or change the date range.' : 'Adjust From / To dates to include activity.'"
                            />
                        </td>
                    </tr>
                @endforelse
            </x-table>
        </div>

        @if ($transactions !== null && $transactions->hasPages())
            <div class="d-flex justify-content-center justify-content-md-end mt-3">
                {{ $transactions->links() }}
            </div>
        @elseif ($transactions !== null && $transactions->total() > 0)
            <div class="text-muted small mt-3">
                Showing {{ $transactions->firstItem() }}–{{ $transactions->lastItem() }} of {{ $transactions->total() }}
            </div>
        @endif
    </x-card>
</div>
