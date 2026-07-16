<div>
    <x-card title="Sign in to PayLedger" subtitle="Use your existing account credentials.">
        <form wire:submit="login" class="vstack gap-3" novalidate>
            <div>
                <label for="email" class="form-label">Email</label>
                <input
                    id="email"
                    type="email"
                    class="form-control @error('email') is-invalid @enderror"
                    wire:model="email"
                    autocomplete="username"
                    required
                    aria-required="true"
                    @error('email') aria-invalid="true" aria-describedby="error-email" @enderror
                >
                <x-field-error name="email" id="error-email" />
            </div>

            <div>
                <label for="password" class="form-label">Password</label>
                <input
                    id="password"
                    type="password"
                    class="form-control @error('password') is-invalid @enderror"
                    wire:model="password"
                    autocomplete="current-password"
                    required
                    aria-required="true"
                    @error('password') aria-invalid="true" aria-describedby="error-password" @enderror
                >
                <x-field-error name="password" id="error-password" />
            </div>

            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="remember" wire:model="remember">
                <label class="form-check-label" for="remember">Remember me</label>
            </div>

            <button
                type="submit"
                class="btn btn-primary w-100"
                wire:loading.attr="disabled"
                wire:target="login"
            >
                <span wire:loading.remove wire:target="login">
                    <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i> Sign in
                </span>
                <span wire:loading wire:target="login">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Signing in…
                </span>
            </button>
        </form>
    </x-card>
</div>
