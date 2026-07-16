<div>
    <x-page-header
        title="Payments"
        subtitle="Browse your payment lifecycle by status."
    >
        <x-slot:actions>
            <a href="{{ route('payments.authorize') }}" class="btn btn-primary btn-sm">
                <i class="bi bi-shield-lock me-1"></i> Authorize
            </a>
        </x-slot:actions>
    </x-page-header>

    @if ($actionSuccessMessage)
        <x-alert type="success" :dismissible="true" :title="$actionSuccessMessage" class="mb-3" />
    @endif

    @if ($actionErrorMessage)
        <x-alert type="danger" :dismissible="true" :message="$actionErrorMessage" class="mb-3" />
    @endif

    <x-loading-inline
        target="setTab,search,perPage,gotoPage,nextPage,previousPage,openConfirm,executeConfirmed"
        message="Updating payments…"
    />

    <x-card title="Payment list" subtitle="Filter by status tab, then search within the list.">
        <ul class="nav nav-pills flex-nowrap overflow-auto gap-2 mb-3 pb-1" role="tablist">
            @foreach ($tabs as $key => $meta)
                <li class="nav-item" role="presentation">
                        <button
                            type="button"
                            class="nav-link text-nowrap {{ $tab === $key ? 'active' : '' }}"
                            wire:click="setTab('{{ $key }}')"
                            wire:key="tab-{{ $key }}"
                            role="tab"
                            aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        >
                        {{ $meta['label'] }}
                        <x-badge :variant="$tab === $key ? 'light' : 'secondary'" class="ms-1">
                            {{ $tabCounts[$key] ?? 0 }}
                        </x-badge>
                    </button>
                </li>
            @endforeach
        </ul>

        <div class="row g-2 g-md-3 align-items-end mb-3">
            <div class="col-12 col-md-8">
                <label for="payments-search" class="form-label small text-muted mb-1">Search</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input
                        id="payments-search"
                        type="search"
                        class="form-control"
                        placeholder="Reference, buyer, seller, or status"
                        wire:model.live.debounce.300ms="search"
                    >
                </div>
            </div>
            <div class="col-6 col-md-4">
                <label for="payments-per-page" class="form-label small text-muted mb-1">Per page</label>
                <select id="payments-per-page" class="form-select" wire:model.live="perPage">
                    <option value="15">15</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                </select>
            </div>
        </div>

        <div wire:loading.class="opacity-50" wire:target="setTab,search,perPage,gotoPage,nextPage,previousPage,executeConfirmed">
            <x-table hover>
                <x-slot:head>
                    <tr>
                        <th>Reference</th>
                        <th class="d-none d-md-table-cell">Buyer</th>
                        <th class="d-none d-md-table-cell">Seller</th>
                        <th>Status</th>
                        <th class="text-end">Amount</th>
                        <th class="d-none d-lg-table-cell">Created</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </x-slot:head>

                @forelse ($payments ?? [] as $payment)
                    <tr wire:key="payment-{{ $payment['id'] }}">
                        <td class="font-monospace small">{{ $payment['reference'] }}</td>
                        <td class="d-none d-md-table-cell small">{{ $payment['buyer'] }}</td>
                        <td class="d-none d-md-table-cell small">{{ $payment['seller'] }}</td>
                        <td>
                            <x-badge :variant="$this->statusBadgeVariant($payment['status'])">
                                {{ str_replace('_', ' ', $payment['status']) }}
                            </x-badge>
                        </td>
                        <td class="text-end font-monospace small">{{ $payment['amount'] }}</td>
                        <td class="d-none d-lg-table-cell text-muted small text-nowrap">{{ $payment['created_at'] }}</td>
                        <td class="text-end">
                            <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                @if ($payment['can_capture'])
                                    <button
                                        type="button"
                                        class="btn btn-success btn-sm"
                                        wire:click="openConfirm('capture', {{ $payment['id'] }})"
                                        wire:loading.attr="disabled"
                                        wire:target="openConfirm,executeConfirmed"
                                    >
                                        <i class="bi bi-box-arrow-in-down me-1"></i>Capture
                                    </button>
                                @endif

                                @if ($payment['can_void'])
                                    <button
                                        type="button"
                                        class="btn btn-outline-secondary btn-sm"
                                        wire:click="openConfirm('void', {{ $payment['id'] }})"
                                        wire:loading.attr="disabled"
                                        wire:target="openConfirm,executeConfirmed"
                                    >
                                        <i class="bi bi-x-circle me-1"></i>Void
                                    </button>
                                @endif

                                @if ($payment['can_release'])
                                    <button
                                        type="button"
                                        class="btn btn-primary btn-sm"
                                        wire:click="openConfirm('release', {{ $payment['id'] }})"
                                        wire:loading.attr="disabled"
                                        wire:target="openConfirm,executeConfirmed"
                                    >
                                        <i class="bi bi-box-arrow-up-right me-1"></i>Release
                                    </button>
                                @endif

                                @if ($payment['can_refund'])
                                    <button
                                        type="button"
                                        class="btn btn-warning btn-sm"
                                        wire:click="openConfirm('refund', {{ $payment['id'] }})"
                                        wire:loading.attr="disabled"
                                        wire:target="openConfirm,executeConfirmed"
                                    >
                                        <i class="bi bi-arrow-counterclockwise me-1"></i>Refund
                                    </button>
                                @endif

                                <a
                                    href="{{ route('payments.show', $payment['id']) }}"
                                    class="btn btn-outline-primary btn-sm"
                                >
                                    <i class="bi bi-eye me-1"></i>
                                    <span class="d-none d-sm-inline">Details</span>
                                </a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="p-0">
                            <x-empty-state
                                icon="bi-credit-card"
                                :title="$search !== '' ? 'No matching payments' : 'No '.strtolower($tabs[$tab]['label'] ?? '').' payments'"
                                :message="$search !== '' ? 'Try another search within this tab.' : 'Authorize a payment to get started.'"
                            >
                                <x-slot:actions>
                                    <a href="{{ route('payments.authorize') }}" class="btn btn-primary btn-sm">
                                        Authorize payment
                                    </a>
                                </x-slot:actions>
                            </x-empty-state>
                        </td>
                    </tr>
                @endforelse
            </x-table>
        </div>

        @if ($payments !== null && $payments->hasPages())
            <div class="d-flex justify-content-center justify-content-md-end mt-3">
                {{ $payments->links() }}
            </div>
        @elseif ($payments !== null && $payments->total() > 0)
            <div class="text-muted small mt-3">
                Showing {{ $payments->firstItem() }}–{{ $payments->lastItem() }} of {{ $payments->total() }}
            </div>
        @endif
    </x-card>

    <x-modal id="paymentActionConfirmModal" title="Confirm {{ $confirmActionLabel }}" size="md" :static="true">
        <form id="payment-action-form" wire:submit="executeConfirmed">
            @error('confirmPaymentId')
                <x-alert type="danger" :dismissible="false" :message="$message" class="mb-3" />
            @enderror

            <p class="mb-2">
                You are about to <strong>{{ strtolower($confirmActionLabel) }}</strong> payment
                <span class="font-monospace">{{ $confirmReference }}</span>
                @if ($confirmAmountLabel !== '')
                    ({{ $confirmAmountLabel }}).
                @else
                    .
                @endif
            </p>

            @if ($confirmAction === 'refund')
                <div class="mb-0">
                    <label for="refundAmount" class="form-label">Refund amount</label>
                    <input
                        id="refundAmount"
                        type="number"
                        min="1"
                        step="1"
                        class="form-control @error('refundAmount') is-invalid @enderror"
                        wire:model="refundAmount"
                        inputmode="numeric"
                        @error('refundAmount') aria-invalid="true" aria-describedby="error-refundAmount refundAmount-help" @else aria-describedby="refundAmount-help" @enderror
                    >
                    <x-field-error name="refundAmount" id="error-refundAmount" />
                    <div id="refundAmount-help" class="form-text">
                        Enter minor units. Defaults to the remaining refundable amount.
                    </div>
                </div>
            @else
                <p class="text-muted small mb-0">This action cannot be undone from this screen.</p>
            @endif
        </form>

        <x-slot:footer>
            <button
                type="button"
                class="btn btn-outline-secondary"
                data-bs-dismiss="modal"
                wire:loading.attr="disabled"
                wire:target="executeConfirmed"
            >
                Cancel
            </button>
            <button
                type="submit"
                form="payment-action-form"
                class="btn {{ $confirmAction === 'void' ? 'btn-secondary' : ($confirmAction === 'refund' ? 'btn-warning' : ($confirmAction === 'capture' ? 'btn-success' : 'btn-primary')) }}"
                wire:loading.attr="disabled"
                wire:target="executeConfirmed"
            >
                <span wire:loading.remove wire:target="executeConfirmed">
                    Confirm {{ $confirmActionLabel }}
                </span>
                <span wire:loading wire:target="executeConfirmed">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Working…
                </span>
            </button>
        </x-slot:footer>
    </x-modal>

    <div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 1100;">
        <div
            id="paymentActionSuccessToast"
            class="toast align-items-center text-bg-success border-0"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            <div class="d-flex">
                <div class="toast-body">
                    <i class="bi bi-check-circle me-1"></i>
                    {{ $actionSuccessMessage ?: 'Payment action completed.' }}
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>
</div>
