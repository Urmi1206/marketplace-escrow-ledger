<div>
    <x-page-header
        title="Profile"
        subtitle="Account settings, security, and API access."
    />

    <div class="row g-3">
        <div class="col-12 col-xl-6">
            <x-card title="User Information" subtitle="Your account identity and wallet.">
                @if ($profileSuccess)
                    <x-alert type="success" :dismissible="true" :message="$profileSuccess" class="mb-3" />
                @endif

                <form wire:submit="updateProfile" class="row g-3">
                    <div class="col-md-6">
                        <label for="profile-name" class="form-label">Name</label>
                        <input
                            id="profile-name"
                            type="text"
                            class="form-control @error('name') is-invalid @enderror"
                            wire:model="name"
                        >
                        @error('name')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="col-md-6">
                        <label for="profile-email" class="form-label">Email</label>
                        <input
                            id="profile-email"
                            type="email"
                            class="form-control @error('email') is-invalid @enderror"
                            wire:model="email"
                        >
                        @error('email')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="col-md-6">
                        <div class="small text-muted">User ID</div>
                        <div class="font-monospace">{{ auth()->id() }}</div>
                    </div>
                    <div class="col-md-6">
                        <div class="small text-muted">Member since</div>
                        <div>{{ auth()->user()?->created_at?->format('Y-m-d') ?? '—' }}</div>
                    </div>
                    <div class="col-md-6">
                        <div class="small text-muted">Wallet</div>
                        <div>
                            @if ($wallet)
                                #{{ $wallet->id }} · {{ $wallet->currency->value }} · {{ $wallet->status->value }}
                            @else
                                —
                            @endif
                        </div>
                    </div>
                    <div class="col-12">
                        <button
                            type="submit"
                            class="btn btn-primary btn-sm"
                            wire:loading.attr="disabled"
                            wire:target="updateProfile"
                        >
                            <span wire:loading.remove wire:target="updateProfile">
                                <i class="bi bi-check2 me-1"></i> Save profile
                            </span>
                            <span wire:loading wire:target="updateProfile">
                                <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                                Saving…
                            </span>
                        </button>
                    </div>
                </form>
            </x-card>
        </div>

        <div class="col-12 col-xl-6">
            <x-card title="Change Password" subtitle="Update your web login password.">
                @if ($passwordSuccess)
                    <x-alert type="success" :dismissible="true" :message="$passwordSuccess" class="mb-3" />
                @endif

                <form wire:submit="updatePassword" class="row g-3">
                    <div class="col-12">
                        <label for="current_password" class="form-label">Current password</label>
                        <input
                            id="current_password"
                            type="password"
                            class="form-control @error('current_password') is-invalid @enderror"
                            wire:model="current_password"
                            autocomplete="current-password"
                        >
                        @error('current_password')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="col-md-6">
                        <label for="password" class="form-label">New password</label>
                        <input
                            id="password"
                            type="password"
                            class="form-control @error('password') is-invalid @enderror"
                            wire:model="password"
                            autocomplete="new-password"
                        >
                        @error('password')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="col-md-6">
                        <label for="password_confirmation" class="form-label">Confirm password</label>
                        <input
                            id="password_confirmation"
                            type="password"
                            class="form-control"
                            wire:model="password_confirmation"
                            autocomplete="new-password"
                        >
                    </div>
                    <div class="col-12">
                        <button
                            type="submit"
                            class="btn btn-primary btn-sm"
                            wire:loading.attr="disabled"
                            wire:target="updatePassword"
                        >
                            <span wire:loading.remove wire:target="updatePassword">
                                <i class="bi bi-shield-lock me-1"></i> Update password
                            </span>
                            <span wire:loading wire:target="updatePassword">
                                <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                                Updating…
                            </span>
                        </button>
                    </div>
                </form>
            </x-card>
        </div>

        <div class="col-12 col-xl-6">
            <x-card title="API Token Information" subtitle="Sanctum personal access tokens for API calls.">
                @if ($tokenSuccess)
                    <x-alert type="success" :dismissible="true" :title="$tokenSuccess" class="mb-3">
                        @if ($plainTextToken)
                            <div class="mt-2">
                                <code class="user-select-all">{{ $plainTextToken }}</code>
                            </div>
                        @endif
                    </x-alert>
                @endif

                <form wire:submit="createToken" class="row g-2 align-items-end mb-3">
                    <div class="col-sm-8">
                        <label for="tokenName" class="form-label">Token name</label>
                        <input
                            id="tokenName"
                            type="text"
                            class="form-control @error('tokenName') is-invalid @enderror"
                            wire:model="tokenName"
                            placeholder="api"
                        >
                        @error('tokenName')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="col-sm-4">
                        <button
                            type="submit"
                            class="btn btn-outline-primary w-100"
                            wire:loading.attr="disabled"
                            wire:target="createToken"
                        >
                            <span wire:loading.remove wire:target="createToken">Create token</span>
                            <span wire:loading wire:target="createToken">
                                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                            </span>
                        </button>
                    </div>
                </form>

                <x-table hover>
                    <x-slot:head>
                        <tr>
                            <th>Name</th>
                            <th class="d-none d-md-table-cell">Last used</th>
                            <th class="d-none d-lg-table-cell">Created</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($tokens as $token)
                        <tr wire:key="token-{{ $token['id'] }}">
                            <td>
                                <div class="fw-semibold">{{ $token['name'] }}</div>
                                <div class="small text-muted">{{ $token['abilities'] }}</div>
                            </td>
                            <td class="d-none d-md-table-cell small">{{ $token['last_used_at'] }}</td>
                            <td class="d-none d-lg-table-cell small">{{ $token['created_at'] }}</td>
                            <td class="text-end">
                                <button
                                    type="button"
                                    class="btn btn-outline-danger btn-sm"
                                    wire:click="revokeToken({{ $token['id'] }})"
                                    wire:confirm="Revoke this API token?"
                                >
                                    Revoke
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="text-center text-muted py-4">No API tokens yet.</td>
                        </tr>
                    @endforelse
                </x-table>
            </x-card>
        </div>

        <div class="col-12 col-xl-6">
            <x-card title="Recent Login" subtitle="Active browser sessions for your account.">
                <x-table hover>
                    <x-slot:head>
                        <tr>
                            <th>When</th>
                            <th>IP</th>
                            <th class="d-none d-md-table-cell">Device</th>
                            <th>Session</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($recentLogins as $login)
                        <tr wire:key="login-{{ $loop->index }}-{{ $login['last_activity'] }}">
                            <td class="small text-nowrap">{{ $login['last_activity'] }}</td>
                            <td class="font-monospace small">{{ $login['ip_address'] }}</td>
                            <td class="d-none d-md-table-cell small text-muted">{{ $login['user_agent'] }}</td>
                            <td>
                                @if ($login['is_current'])
                                    <x-badge variant="success">Current</x-badge>
                                @else
                                    <x-badge variant="secondary">Active</x-badge>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="text-center text-muted py-4">
                                No recent sessions found. Sessions appear when the database session driver is enabled.
                            </td>
                        </tr>
                    @endforelse
                </x-table>

                <div class="mt-3">
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm">
                            <i class="bi bi-box-arrow-right me-1"></i> Logout
                        </button>
                    </form>
                </div>
            </x-card>
        </div>
    </div>
</div>
