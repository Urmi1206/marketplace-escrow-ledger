<div wire:init="load">
    <x-page-header
        title="Wallet"
        subtitle="Balances and recent ledger entries for your wallet."
    >
        <x-slot:actions>
            <button
                type="button"
                class="btn btn-primary btn-sm"
                wire:click="openDepositModal"
                wire:loading.attr="disabled"
                wire:target="openDepositModal,openWithdrawModal,openTransferModal,deposit,withdraw,transfer,load"
                @disabled(! $loaded || $currency === '—')
            >
                <i class="bi bi-plus-lg me-1"></i> Deposit
            </button>
            <button
                type="button"
                class="btn btn-outline-danger btn-sm"
                wire:click="openWithdrawModal"
                wire:loading.attr="disabled"
                wire:target="openDepositModal,openWithdrawModal,openTransferModal,deposit,withdraw,transfer,load"
                @disabled(! $loaded || $currency === '—')
            >
                <i class="bi bi-dash-lg me-1"></i> Withdraw
            </button>
            <button
                type="button"
                class="btn btn-outline-info btn-sm"
                wire:click="openTransferModal"
                wire:loading.attr="disabled"
                wire:target="openDepositModal,openWithdrawModal,openTransferModal,deposit,withdraw,transfer,load"
                @disabled(! $loaded || $currency === '—')
            >
                <i class="bi bi-arrow-left-right me-1"></i> Transfer
            </button>
            <button
                type="button"
                class="btn btn-outline-secondary btn-sm"
                wire:click="refreshWallet"
                wire:loading.attr="disabled"
                wire:target="load,refreshWallet,deposit,withdraw,transfer"
            >
                <span wire:loading.remove wire:target="load,refreshWallet,deposit,withdraw,transfer">
                    <i class="bi bi-arrow-clockwise me-1"></i> Refresh
                </span>
                <span wire:loading wire:target="load,refreshWallet,deposit,withdraw,transfer">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Loading
                </span>
            </button>
            <a href="{{ route('statements') }}" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-receipt me-1"></i> Statements
            </a>
        </x-slot:actions>
    </x-page-header>

    @if ($depositSuccessMessage)
        <x-alert type="success" :dismissible="true" :title="$depositSuccessMessage" class="mb-3" />
    @endif

    @if ($withdrawSuccessMessage)
        <x-alert type="success" :dismissible="true" :title="$withdrawSuccessMessage" class="mb-3" />
    @endif

    @if ($transferSuccessMessage)
        <x-alert type="success" :dismissible="true" :title="$transferSuccessMessage" class="mb-3" />
    @endif

    @if ($depositErrorMessage)
        <x-alert type="danger" :dismissible="true" :message="$depositErrorMessage" class="mb-3" />
    @endif

    @if ($withdrawErrorMessage)
        <x-alert type="danger" :dismissible="true" :message="$withdrawErrorMessage" class="mb-3" />
    @endif

    @if ($transferErrorMessage)
        <x-alert type="danger" :dismissible="true" :message="$transferErrorMessage" class="mb-3" />
    @endif

    <x-loading-inline
        target="load,refreshWallet,deposit,withdraw,transfer,search,perPage,gotoPage,nextPage,previousPage"
        message="Updating wallet…"
    />

    @if (! $loaded)
        <x-skeleton-stats :count="5" class="mb-3" />
        <div class="app-card p-4">
            <x-skeleton :lines="5" />
        </div>
    @else
        <div class="row g-3 mb-3" wire:loading.class="opacity-50" wire:target="refreshWallet,deposit,withdraw,transfer">
            <div class="col-12 col-sm-6 col-xl">
                <x-stat-card
                    label="Ledger Balance"
                    :value="$ledgerBalance"
                    icon="bi-cash-stack"
                    hint="From journal entries"
                    variant="primary"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <x-stat-card
                    label="Held Balance"
                    :value="$heldBalance"
                    icon="bi-lock"
                    hint="Active holds"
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
                    label="Currency"
                    :value="$currency"
                    icon="bi-currency-exchange"
                    hint="Wallet currency"
                    variant="info"
                />
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <x-stat-card
                    label="Wallet Status"
                    :value="ucfirst($walletStatus)"
                    icon="bi-shield-check"
                    hint="Account state"
                    :variant="$this->statusBadgeVariant($walletStatus)"
                />
            </div>
        </div>

        <x-card title="Recent ledger entries" subtitle="Searchable history of wallet journal lines.">
            <div class="row g-2 g-md-3 align-items-end mb-3">
                <div class="col-12 col-md-8">
                    <label for="wallet-search" class="form-label small text-muted mb-1">Search</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input
                            id="wallet-search"
                            type="search"
                            class="form-control"
                            placeholder="Reference, type, status, or description"
                            wire:model.live.debounce.300ms="search"
                        >
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <label for="wallet-per-page" class="form-label small text-muted mb-1">Per page</label>
                    <select id="wallet-per-page" class="form-select" wire:model.live="perPage">
                        <option value="10">10</option>
                        <option value="25">25</option>
                        <option value="50">50</option>
                    </select>
                </div>
            </div>

            <div wire:loading.class="opacity-50" wire:target="search,perPage,gotoPage,nextPage,previousPage,deposit,withdraw,transfer">
                <x-table hover>
                    <x-slot:head>
                        <tr>
                            <th>Reference</th>
                            <th>Type</th>
                            <th class="d-none d-md-table-cell">Description</th>
                            <th>Status</th>
                            <th class="d-none d-lg-table-cell">When</th>
                            <th class="text-end">Amount</th>
                        </tr>
                    </x-slot:head>

                    @forelse ($entries ?? [] as $entry)
                        <tr wire:key="ledger-entry-{{ $entry['id'] }}">
                            <td class="font-monospace small">{{ $entry['reference'] }}</td>
                            <td>
                                <x-badge :variant="$this->typeBadgeVariant($entry['type'])">
                                    {{ str_replace('_', ' ', $entry['type']) }}
                                </x-badge>
                            </td>
                            <td class="d-none d-md-table-cell small text-muted">
                                {{ $entry['description'] ?: '—' }}
                            </td>
                            <td>
                                <x-badge :variant="$this->statusBadgeVariant($entry['status'])">
                                    {{ $entry['status'] }}
                                </x-badge>
                            </td>
                            <td class="d-none d-lg-table-cell text-muted small text-nowrap">
                                {{ $entry['created_at'] }}
                            </td>
                            <td class="text-end font-monospace small">{{ $entry['formatted_amount'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="p-0">
                                <x-empty-state
                                    icon="bi-journal-text"
                                    :title="$search !== '' ? 'No matching entries' : 'No ledger entries yet'"
                                    :message="$search !== '' ? 'Try a different search term.' : 'Wallet journal lines will appear after your first transaction.'"
                                />
                            </td>
                        </tr>
                    @endforelse
                </x-table>
            </div>

            @if ($entries !== null && $entries->hasPages())
                <div class="d-flex justify-content-center justify-content-md-end mt-3">
                    {{ $entries->links() }}
                </div>
            @endif
        </x-card>
    @endif

    <x-modal id="depositModal" title="Deposit Money" size="md" :static="true">
        <form id="deposit-form" wire:submit="deposit">
            @if ($depositErrorMessage)
                <x-alert type="danger" :dismissible="false" :message="$depositErrorMessage" class="mb-3" />
            @endif

            <div class="mb-3">
                <label for="depositAmount" class="form-label">Amount</label>
                <input
                    id="depositAmount"
                    type="number"
                    min="1"
                    step="1"
                    class="form-control @error('depositAmount') is-invalid @enderror"
                    placeholder="e.g. 10000"
                    wire:model="depositAmount"
                    inputmode="numeric"
                    @error('depositAmount') aria-invalid="true" aria-describedby="error-depositAmount depositAmount-help" @else aria-describedby="depositAmount-help" @enderror
                >
                <x-field-error name="depositAmount" id="error-depositAmount" />
                <div id="depositAmount-help" class="form-text">
                    Enter minor units (10000 = 100.00 {{ $depositCurrency !== '' ? $depositCurrency : $currency }}).
                </div>
            </div>

            <div class="mb-3">
                <label for="depositCurrency" class="form-label">Currency</label>
                <select
                    id="depositCurrency"
                    class="form-select @error('depositCurrency') is-invalid @enderror"
                    wire:model="depositCurrency"
                    @error('depositCurrency') aria-invalid="true" aria-describedby="error-depositCurrency" @enderror
                >
                    @foreach ($currencies as $option)
                        <option value="{{ $option->value }}">{{ $option->value }}</option>
                    @endforeach
                </select>
                <x-field-error name="depositCurrency" id="error-depositCurrency" />
                <div class="form-text">Defaults to your wallet currency ({{ $currency }}).</div>
            </div>

            <div class="mb-0">
                <label for="depositDescription" class="form-label">Description <span class="text-muted fw-normal">(optional)</span></label>
                <input
                    id="depositDescription"
                    type="text"
                    maxlength="255"
                    class="form-control @error('depositDescription') is-invalid @enderror"
                    placeholder="Optional note for this deposit"
                    wire:model="depositDescription"
                    @error('depositDescription') aria-invalid="true" aria-describedby="error-depositDescription" @enderror
                >
                <x-field-error name="depositDescription" id="error-depositDescription" />
            </div>
        </form>

        <x-slot:footer>
            <button
                type="button"
                class="btn btn-outline-secondary"
                data-bs-dismiss="modal"
                wire:loading.attr="disabled"
                wire:target="deposit"
            >
                Cancel
            </button>
            <button
                type="submit"
                form="deposit-form"
                class="btn btn-primary"
                wire:loading.attr="disabled"
                wire:target="deposit"
            >
                <span wire:loading.remove wire:target="deposit">
                    <i class="bi bi-plus-circle me-1"></i> Deposit
                </span>
                <span wire:loading wire:target="deposit">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Depositing…
                </span>
            </button>
        </x-slot:footer>
    </x-modal>

    <x-modal id="withdrawModal" title="Withdraw Money" size="md" :static="true">
        <form id="withdraw-form" wire:submit="withdraw">
            @if ($withdrawErrorMessage)
                <x-alert type="danger" :dismissible="false" :message="$withdrawErrorMessage" class="mb-3" />
            @endif

            <div class="mb-3">
                <label for="withdrawAmount" class="form-label">Amount</label>
                <input
                    id="withdrawAmount"
                    type="number"
                    min="1"
                    step="1"
                    class="form-control @error('withdrawAmount') is-invalid @enderror"
                    placeholder="e.g. 5000"
                    wire:model="withdrawAmount"
                    inputmode="numeric"
                    @error('withdrawAmount') aria-invalid="true" aria-describedby="error-withdrawAmount withdrawAmount-help" @else aria-describedby="withdrawAmount-help" @enderror
                >
                <x-field-error name="withdrawAmount" id="error-withdrawAmount" />
                <div id="withdrawAmount-help" class="form-text">
                    Enter minor units (5000 = 50.00 {{ $withdrawCurrency !== '' ? $withdrawCurrency : $currency }}). Available: {{ $availableBalance }}.
                </div>
            </div>

            <div class="mb-3">
                <label for="withdrawCurrency" class="form-label">Currency</label>
                <select
                    id="withdrawCurrency"
                    class="form-select @error('withdrawCurrency') is-invalid @enderror"
                    wire:model="withdrawCurrency"
                    @error('withdrawCurrency') aria-invalid="true" aria-describedby="error-withdrawCurrency" @enderror
                >
                    @foreach ($currencies as $option)
                        <option value="{{ $option->value }}">{{ $option->value }}</option>
                    @endforeach
                </select>
                <x-field-error name="withdrawCurrency" id="error-withdrawCurrency" />
                <div class="form-text">Defaults to your wallet currency ({{ $currency }}).</div>
            </div>

            <div class="mb-0">
                <label for="withdrawDescription" class="form-label">Description <span class="text-muted fw-normal">(optional)</span></label>
                <input
                    id="withdrawDescription"
                    type="text"
                    maxlength="255"
                    class="form-control @error('withdrawDescription') is-invalid @enderror"
                    placeholder="Optional note for this withdrawal"
                    wire:model="withdrawDescription"
                    @error('withdrawDescription') aria-invalid="true" aria-describedby="error-withdrawDescription" @enderror
                >
                <x-field-error name="withdrawDescription" id="error-withdrawDescription" />
            </div>
        </form>

        <x-slot:footer>
            <button
                type="button"
                class="btn btn-outline-secondary"
                data-bs-dismiss="modal"
                wire:loading.attr="disabled"
                wire:target="withdraw"
            >
                Cancel
            </button>
            <button
                type="submit"
                form="withdraw-form"
                class="btn btn-danger"
                wire:loading.attr="disabled"
                wire:target="withdraw"
            >
                <span wire:loading.remove wire:target="withdraw">
                    <i class="bi bi-dash-circle me-1"></i> Withdraw
                </span>
                <span wire:loading wire:target="withdraw">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Withdrawing…
                </span>
            </button>
        </x-slot:footer>
    </x-modal>

    <x-modal id="transferModal" title="Transfer Money" size="md" :static="true">
        <form id="transfer-form" wire:submit="transfer">
            @if ($transferErrorMessage)
                <x-alert type="danger" :dismissible="false" :message="$transferErrorMessage" class="mb-3" />
            @endif

            <div class="mb-3" role="group" aria-labelledby="transfer-recipient-heading">
                <div id="transfer-recipient-heading" class="form-label">Recipient</div>

                @if ($transferRecipientId)
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge text-bg-info text-wrap text-start">
                            <i class="bi bi-person-check me-1"></i>{{ $transferRecipientLabel }}
                        </span>
                        <button
                            type="button"
                            class="btn btn-sm btn-outline-secondary"
                            wire:click="clearTransferRecipient"
                        >
                            Change
                        </button>
                    </div>
                @else
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input
                            id="transferRecipientSearch"
                            type="search"
                            class="form-control @error('transferRecipientId') is-invalid @enderror"
                            placeholder="Search by name or email"
                            wire:model.live.debounce.300ms="transferRecipientSearch"
                            autocomplete="off"
                            aria-labelledby="transfer-recipient-heading"
                            @error('transferRecipientId') aria-invalid="true" aria-describedby="error-transferRecipientId" @enderror
                        >
                    </div>

                    @if ($transferRecipients !== [])
                        <div class="list-group mt-2 shadow-sm" style="max-height: 12rem; overflow-y: auto;">
                            @foreach ($transferRecipients as $recipient)
                                <button
                                    type="button"
                                    class="list-group-item list-group-item-action py-2"
                                    wire:key="transfer-recipient-{{ $recipient['id'] }}"
                                    wire:click="selectTransferRecipient({{ $recipient['id'] }})"
                                >
                                    <div class="fw-semibold small">{{ $recipient['label'] }}</div>
                                </button>
                            @endforeach
                        </div>
                    @elseif (trim($transferRecipientSearch) !== '')
                        <div class="form-text text-warning mt-1">No matching recipients with the same currency.</div>
                    @else
                        <div class="form-text mt-1">Type at least one character to search recipients.</div>
                    @endif
                @endif

                <x-field-error name="transferRecipientId" id="error-transferRecipientId" />
            </div>

            <div class="mb-3">
                <label for="transferAmount" class="form-label">Amount</label>
                <input
                    id="transferAmount"
                    type="number"
                    min="1"
                    step="1"
                    class="form-control @error('transferAmount') is-invalid @enderror"
                    placeholder="e.g. 10000"
                    wire:model="transferAmount"
                    inputmode="numeric"
                    @error('transferAmount') aria-invalid="true" aria-describedby="error-transferAmount transferAmount-help" @else aria-describedby="transferAmount-help" @enderror
                >
                <x-field-error name="transferAmount" id="error-transferAmount" />
                <div id="transferAmount-help" class="form-text">
                    Enter minor units (10000 = 100.00 {{ $transferCurrency !== '' ? $transferCurrency : $currency }}). Available: {{ $availableBalance }}.
                </div>
            </div>

            <div class="mb-3">
                <label for="transferCurrency" class="form-label">Currency</label>
                <select
                    id="transferCurrency"
                    class="form-select @error('transferCurrency') is-invalid @enderror"
                    wire:model="transferCurrency"
                    @error('transferCurrency') aria-invalid="true" aria-describedby="error-transferCurrency" @enderror
                >
                    @foreach ($currencies as $option)
                        <option value="{{ $option->value }}">{{ $option->value }}</option>
                    @endforeach
                </select>
                <x-field-error name="transferCurrency" id="error-transferCurrency" />
                <div class="form-text">Defaults to your wallet currency ({{ $currency }}).</div>
            </div>

            <div class="mb-0">
                <label for="transferDescription" class="form-label">Description <span class="text-muted fw-normal">(optional)</span></label>
                <input
                    id="transferDescription"
                    type="text"
                    maxlength="255"
                    class="form-control @error('transferDescription') is-invalid @enderror"
                    placeholder="Optional note for this transfer"
                    wire:model="transferDescription"
                    @error('transferDescription') aria-invalid="true" aria-describedby="error-transferDescription" @enderror
                >
                <x-field-error name="transferDescription" id="error-transferDescription" />
            </div>
        </form>

        <x-slot:footer>
            <button
                type="button"
                class="btn btn-outline-secondary"
                data-bs-dismiss="modal"
                wire:loading.attr="disabled"
                wire:target="transfer"
            >
                Cancel
            </button>
            <button
                type="submit"
                form="transfer-form"
                class="btn btn-info"
                wire:loading.attr="disabled"
                wire:target="transfer"
            >
                <span wire:loading.remove wire:target="transfer">
                    <i class="bi bi-arrow-left-right me-1"></i> Transfer
                </span>
                <span wire:loading wire:target="transfer">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Transferring…
                </span>
            </button>
        </x-slot:footer>
    </x-modal>

    <div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 1100;">
        <div
            id="depositSuccessToast"
            class="toast align-items-center text-bg-success border-0"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            <div class="d-flex">
                <div class="toast-body">
                    <i class="bi bi-check-circle me-1"></i>
                    {{ $depositSuccessMessage ?: 'Deposit successful.' }}
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
        <div
            id="withdrawSuccessToast"
            class="toast align-items-center text-bg-success border-0"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            <div class="d-flex">
                <div class="toast-body">
                    <i class="bi bi-check-circle me-1"></i>
                    {{ $withdrawSuccessMessage ?: 'Withdrawal successful.' }}
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
        <div
            id="transferSuccessToast"
            class="toast align-items-center text-bg-success border-0"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            <div class="d-flex">
                <div class="toast-body">
                    <i class="bi bi-check-circle me-1"></i>
                    {{ $transferSuccessMessage ?: 'Transfer successful.' }}
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>
</div>
