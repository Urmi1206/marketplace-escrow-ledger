<div>
    <x-page-header
        title="Authorize Payment"
        subtitle="Place an ACTIVE hold without moving ledger funds."
    >
        <x-slot:actions>
            <a href="{{ route('payments.index') }}" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-credit-card-2-front me-1"></i> All payments
            </a>
        </x-slot:actions>
    </x-page-header>

    @if ($successMessage)
        <x-alert type="success" :dismissible="true" :title="$successMessage">
            <div class="small mt-1">
                <div><span class="text-muted">Payment:</span> <span class="font-monospace">{{ $successPaymentReference }}</span></div>
                <div><span class="text-muted">Hold:</span> <span class="font-monospace">{{ $successHoldReference }}</span></div>
                @if ($successAvailableBalance)
                    <div><span class="text-muted">Available balance:</span> {{ $successAvailableBalance }}</div>
                @endif
            </div>
        </x-alert>
    @endif

    <x-card title="Authorization form" subtitle="Uses the existing HoldService authorize flow (POST /api/payments/authorize).">
        @if ($buyerWallet === null)
            <x-alert type="warning" :dismissible="false" message="No wallet found for your account. Authorize is unavailable." />
        @else
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <div class="small text-muted">Your wallet</div>
                    <div class="fw-semibold">#{{ $buyerWallet->id }} · {{ $buyerWallet->currency->value }}</div>
                </div>
                <div class="col-md-4">
                    <div class="small text-muted">Amount unit</div>
                    <div class="fw-semibold">Minor units (e.g. paise / cents)</div>
                </div>
            </div>

            <form wire:submit="authorizePayment" class="row g-3">
                <div class="col-12 col-lg-6">
                    <label for="seller_wallet_id" class="form-label">Seller</label>
                    <select
                        id="seller_wallet_id"
                        class="form-select @error('seller_wallet_id') is-invalid @enderror"
                        wire:model="seller_wallet_id"
                        @disabled($sellers === [])
                        @error('seller_wallet_id') aria-invalid="true" aria-describedby="error-seller_wallet_id" @enderror
                    >
                        <option value="">Select seller wallet</option>
                        @foreach ($sellers as $seller)
                            <option value="{{ $seller['id'] }}">{{ $seller['label'] }}</option>
                        @endforeach
                    </select>
                    <x-field-error name="seller_wallet_id" id="error-seller_wallet_id" />
                    @if ($sellers === [])
                        <div class="form-text text-warning">No other wallets share your currency.</div>
                    @endif
                </div>

                <div class="col-12 col-sm-6 col-lg-3">
                    <label for="amount" class="form-label">Amount</label>
                    <input
                        id="amount"
                        type="number"
                        min="1"
                        step="1"
                        class="form-control @error('amount') is-invalid @enderror"
                        placeholder="e.g. 10000"
                        wire:model="amount"
                        inputmode="numeric"
                        @error('amount') aria-invalid="true" aria-describedby="error-amount amount-help" @else aria-describedby="amount-help" @enderror
                    >
                    <x-field-error name="amount" id="error-amount" />
                    <div id="amount-help" class="form-text">Enter minor units (10000 = 100.00 {{ $currency }}).</div>
                </div>

                <div class="col-6 col-sm-3 col-lg-3">
                    <label for="currency" class="form-label">Currency</label>
                    <select
                        id="currency"
                        class="form-select @error('currency') is-invalid @enderror"
                        wire:model="currency"
                        @error('currency') aria-invalid="true" aria-describedby="error-currency" @enderror
                    >
                        @foreach ($currencies as $option)
                            <option value="{{ $option->value }}">{{ $option->value }}</option>
                        @endforeach
                    </select>
                    <x-field-error name="currency" id="error-currency" />
                </div>

                <div class="col-6 col-sm-3 col-lg-3">
                    <label for="expires_in_minutes" class="form-label">Expiration</label>
                    <div class="input-group">
                        <input
                            id="expires_in_minutes"
                            type="number"
                            min="1"
                            max="10080"
                            class="form-control @error('expires_in_minutes') is-invalid @enderror"
                            wire:model="expires_in_minutes"
                        >
                        <span class="input-group-text">min</span>
                    </div>
                    @error('expires_in_minutes')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                    <div class="form-text">Hold expires after this many minutes (default 30).</div>
                </div>

                <div class="col-12">
                    <button
                        type="submit"
                        class="btn btn-primary"
                        wire:loading.attr="disabled"
                        wire:target="authorizePayment"
                        @disabled($sellers === [])
                    >
                        <span wire:loading.remove wire:target="authorizePayment">
                            <i class="bi bi-shield-lock me-1"></i> Authorize
                        </span>
                        <span wire:loading wire:target="authorizePayment">
                            <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                            Authorizing…
                        </span>
                    </button>
                </div>
            </form>
        @endif
    </x-card>
</div>
