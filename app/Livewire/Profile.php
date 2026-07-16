<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Profile')]
final class Profile extends Component
{
    public string $name = '';

    public string $email = '';

    public string $current_password = '';

    public string $password = '';

    public string $password_confirmation = '';

    public string $tokenName = 'api';

    public ?string $profileSuccess = null;

    public ?string $passwordSuccess = null;

    public ?string $tokenSuccess = null;

    public ?string $plainTextToken = null;

    public function mount(): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        $this->name = $user->name;
        $this->email = $user->email;
    }

    public function updateProfile(): void
    {
        $this->profileSuccess = null;

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'name' => 'You must be signed in.',
            ]);
        }

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id],
        ]);

        $user->forceFill([
            'name' => $this->name,
            'email' => $this->email,
        ])->save();

        $this->profileSuccess = 'Profile updated successfully.';
    }

    public function updatePassword(): void
    {
        $this->passwordSuccess = null;

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'current_password' => 'You must be signed in.',
            ]);
        }

        $this->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        if (! Hash::check($this->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }

        $user->forceFill([
            'password' => $this->password,
        ])->save();

        $this->reset(['current_password', 'password', 'password_confirmation']);
        $this->passwordSuccess = 'Password changed successfully.';
    }

    public function createToken(): void
    {
        $this->tokenSuccess = null;
        $this->plainTextToken = null;

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'tokenName' => 'You must be signed in.',
            ]);
        }

        $this->validate([
            'tokenName' => ['required', 'string', 'max:100'],
        ]);

        $newToken = $user->createToken($this->tokenName);
        $this->plainTextToken = $newToken->plainTextToken;
        $this->tokenSuccess = 'API token created. Copy it now — it will not be shown again.';
        $this->tokenName = 'api';
    }

    public function revokeToken(int $tokenId): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        /** @var PersonalAccessToken|null $token */
        $token = $user->tokens()->whereKey($tokenId)->first();

        if ($token === null) {
            return;
        }

        $token->delete();

        if ($this->plainTextToken !== null) {
            $this->plainTextToken = null;
            $this->tokenSuccess = null;
        }
    }

    public function render(): View
    {
        $user = Auth::user();
        $tokens = [];
        $recentLogins = [];
        $wallet = null;

        if ($user instanceof User) {
            $wallet = $user->wallet;
            $timezoneConfig = config('app.timezone');
            $timezone = is_string($timezoneConfig) ? $timezoneConfig : 'UTC';

            $tokens = $user->tokens()
                ->orderByDesc('last_used_at')
                ->orderByDesc('created_at')
                ->get()
                ->map(function (PersonalAccessToken $token) use ($timezone): array {
                    return [
                        'id' => $token->id,
                        'name' => $token->name,
                        'abilities' => $this->formatAbilities($token->abilities),
                        'last_used_at' => $token->last_used_at?->timezone($timezone)->format('Y-m-d H:i') ?? 'Never',
                        'created_at' => ($token->created_at ?? now())->timezone($timezone)->format('Y-m-d H:i'),
                        'expires_at' => $token->expires_at?->timezone($timezone)->format('Y-m-d H:i') ?? 'Never',
                    ];
                })
                ->all();

            $recentLogins = $this->recentLoginsFor($user->id, $timezone);
        }

        return view('livewire.profile', [
            'wallet' => $wallet,
            'tokens' => $tokens,
            'recentLogins' => $recentLogins,
        ]);
    }

    /**
     * @return list<array{
     *     ip_address: string,
     *     user_agent: string,
     *     last_activity: string,
     *     is_current: bool
     * }>
     */
    private function recentLoginsFor(int $userId, string $timezone): array
    {
        if (! $this->sessionsTableAvailable()) {
            return [];
        }

        $currentSessionId = session()->getId();

        $rows = DB::table('sessions')
            ->where('user_id', $userId)
            ->orderByDesc('last_activity')
            ->limit(10)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity']);

        $logins = [];

        foreach ($rows as $row) {
            $lastActivity = $this->toInt($row->last_activity);
            $sessionId = $this->toString($row->id);
            $ip = $this->toString($row->ip_address);
            $agent = $this->toString($row->user_agent);

            $logins[] = [
                'ip_address' => $ip !== '' ? $ip : '—',
                'user_agent' => $this->shortUserAgent($agent !== '' ? $agent : null),
                'last_activity' => now()->setTimestamp($lastActivity)->timezone($timezone)->format('Y-m-d H:i'),
                'is_current' => $sessionId !== '' && $sessionId === $currentSessionId,
            ];
        }

        return $logins;
    }

    private function sessionsTableAvailable(): bool
    {
        try {
            return DB::getSchemaBuilder()->hasTable('sessions');
        } catch (\Throwable) {
            return false;
        }
    }

    private function shortUserAgent(?string $userAgent): string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return 'Unknown device';
        }

        $agent = trim($userAgent);

        if (strlen($agent) <= 80) {
            return $agent;
        }

        return substr($agent, 0, 77).'…';
    }

    private function formatAbilities(mixed $abilities): string
    {
        if (! is_array($abilities) || $abilities === []) {
            return '*';
        }

        $labels = [];

        foreach ($abilities as $ability) {
            if (is_string($ability) && $ability !== '') {
                $labels[] = $ability;
            }
        }

        return $labels === [] ? '*' : implode(', ', $labels);
    }

    private function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }

    private function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }
}
