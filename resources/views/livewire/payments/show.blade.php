<div>
    <x-page-header
        title="Payment Details"
        :subtitle="'Reference '.$reference"
    >
        <x-slot:actions>
            <a href="{{ route('payments.index') }}" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to payments
            </a>
        </x-slot:actions>
    </x-page-header>

    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-7 order-2 order-lg-1">
            <x-card title="Summary" subtitle="Read-only payment snapshot.">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <span class="font-monospace small">{{ $reference }}</span>
                    <x-badge :variant="$this->statusBadgeVariant($status)">
                        {{ strtoupper(str_replace('_', ' ', $status)) }}
                    </x-badge>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="small text-muted">Buyer</div>
                        <div class="fw-semibold">{{ $buyerName }}</div>
                        <div class="small text-muted text-break">{{ $buyerEmail }}</div>
                    </div>
                    <div class="col-md-6">
                        <div class="small text-muted">Seller</div>
                        <div class="fw-semibold">{{ $sellerName }}</div>
                        <div class="small text-muted text-break">{{ $sellerEmail }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <div class="small text-muted">Amount</div>
                        <div class="fw-semibold font-monospace">{{ $amount }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <div class="small text-muted">Fee</div>
                        <div class="fw-semibold font-monospace">{{ $fee }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <div class="small text-muted">Net Amount</div>
                        <div class="fw-semibold font-monospace">{{ $netAmount }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <div class="small text-muted">Refunded</div>
                        <div class="fw-semibold font-monospace">{{ $refundedAmount }}</div>
                    </div>
                </div>
            </x-card>

            <x-card title="Transaction References" subtitle="Ledger references linked to this payment.">
                @if (count($transactionReferences) === 0)
                    <p class="text-muted mb-0">No transaction references yet.</p>
                @else
                    <ul class="list-unstyled mb-0 d-flex flex-column gap-2">
                        @foreach ($transactionReferences as $txRef)
                            <li class="font-monospace small border rounded-3 px-3 py-2 bg-body-tertiary" wire:key="tx-ref-{{ $txRef }}">
                                {{ $txRef }}
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>

            <x-card title="Hold" subtitle="Authorization hold linked to this payment.">
                @if ($hold === null)
                    <p class="text-muted mb-0">No hold record linked.</p>
                @else
                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3">
                            <div class="small text-muted">Hold ID</div>
                            <div class="fw-semibold">#{{ $hold['id'] }}</div>
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <div class="small text-muted">Status</div>
                            <x-badge variant="secondary">{{ $hold['status'] }}</x-badge>
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <div class="small text-muted">Amount</div>
                            <div class="font-monospace">{{ $hold['amount'] }}</div>
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <div class="small text-muted">Created</div>
                            <div>{{ $hold['created_at'] }}</div>
                        </div>
                        <div class="col-sm-6 col-lg-4">
                            <div class="small text-muted">Expires</div>
                            <div>{{ $hold['expires_at'] ?? '—' }}</div>
                        </div>
                        <div class="col-sm-6 col-lg-4">
                            <div class="small text-muted">Captured</div>
                            <div>{{ $hold['captured_at'] ?? '—' }}</div>
                        </div>
                        <div class="col-sm-6 col-lg-4">
                            <div class="small text-muted">Voided</div>
                            <div>{{ $hold['voided_at'] ?? '—' }}</div>
                        </div>
                    </div>
                @endif
            </x-card>

            <x-card title="Ledger Transactions" subtitle="Journal posts related to this payment.">
                @forelse ($ledgerTransactions as $tx)
                    <div class="border rounded-3 p-3 mb-3" wire:key="ledger-{{ $tx['reference'] }}">
                        <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                            <div>
                                <div class="font-monospace small">{{ $tx['reference'] }}</div>
                                <div class="small text-muted">{{ $tx['description'] ?: '—' }}</div>
                            </div>
                            <div class="text-md-end">
                                <x-badge variant="primary">{{ str_replace('_', ' ', $tx['type']) }}</x-badge>
                                <x-badge variant="secondary" class="ms-1">{{ $tx['status'] }}</x-badge>
                                <div class="small text-muted mt-1">{{ $tx['created_at'] }}</div>
                            </div>
                        </div>
                        <x-table>
                            <x-slot:head>
                                <tr>
                                    <th>Account</th>
                                    <th>Type</th>
                                    <th class="text-end">Amount</th>
                                </tr>
                            </x-slot:head>
                            @foreach ($tx['entries'] as $entry)
                                <tr>
                                    <td>{{ $entry['account'] }}</td>
                                    <td>{{ $entry['entry_type'] }}</td>
                                    <td class="text-end font-monospace small">{{ $entry['amount'] }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    </div>
                @empty
                    <p class="text-muted mb-0">No ledger transactions for this payment yet.</p>
                @endforelse
            </x-card>

            <x-card title="Audit Logs" subtitle="Immutable audit trail for this payment entity.">
                <x-table hover>
                    <x-slot:head>
                        <tr>
                            <th>When</th>
                            <th>Action</th>
                            <th class="d-none d-md-table-cell">Actor</th>
                            <th class="d-none d-lg-table-cell">Request</th>
                            <th class="d-none d-xl-table-cell">Metadata</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($auditLogs as $log)
                        <tr wire:key="audit-{{ $log['request_id'] }}-{{ $loop->index }}">
                            <td class="small text-nowrap">{{ $log['created_at'] }}</td>
                            <td>
                                <x-badge variant="info">{{ $log['action'] }}</x-badge>
                            </td>
                            <td class="d-none d-md-table-cell small">{{ $log['actor'] }}</td>
                            <td class="d-none d-lg-table-cell font-monospace small">{{ $log['request_id'] }}</td>
                            <td class="d-none d-xl-table-cell">
                                <code class="small text-break">{{ $log['metadata'] }}</code>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">No audit logs yet.</td>
                        </tr>
                    @endforelse
                </x-table>
            </x-card>
        </div>

        <div class="col-12 col-lg-5 order-1 order-lg-2">
            <x-card title="Status Timeline" subtitle="AUTHORIZED → CAPTURED → RELEASED → REFUNDED → REVERSED.">
                <ol class="payment-timeline list-unstyled mb-0">
                    @foreach ($timeline as $step)
                        <li
                            class="payment-timeline-item payment-timeline-item--{{ $step['state'] }}"
                            wire:key="timeline-{{ $step['key'] }}"
                        >
                            <div class="payment-timeline-marker" aria-hidden="true"></div>
                            <div class="payment-timeline-body">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                    <div class="fw-semibold text-uppercase">{{ $step['label'] }}</div>
                                    <x-badge :variant="match($step['state']) {
                                        'completed' => 'success',
                                        'current' => 'primary',
                                        'skipped' => 'secondary',
                                        default => 'light',
                                    }">
                                        {{ $step['state'] }}
                                    </x-badge>
                                </div>
                                <div class="small text-muted mt-1">{{ $step['description'] }}</div>
                                <div class="small mt-1 font-monospace">
                                    @if ($step['at'])
                                        <i class="bi bi-clock me-1" aria-hidden="true"></i>{{ $step['at'] }}
                                    @else
                                        —
                                    @endif
                                </div>
                                @if (! $loop->last)
                                    <div class="payment-timeline-arrow text-muted" aria-hidden="true">↓</div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            </x-card>
        </div>
    </div>
</div>
