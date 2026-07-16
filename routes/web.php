<?php

declare(strict_types=1);

use App\Livewire\Auth\Login;
use App\Livewire\Dashboard;
use App\Livewire\Payments\Authorize;
use App\Livewire\Payments\Captured;
use App\Livewire\Payments\Index as PaymentsIndex;
use App\Livewire\Payments\Refunds;
use App\Livewire\Payments\Released;
use App\Livewire\Payments\Show as PaymentShow;
use App\Livewire\Profile;
use App\Livewire\Statements;
use App\Livewire\Wallet;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', Login::class)->name('login');
});

Route::post('/logout', function () {
    Auth::logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect()->route('login');
})->middleware('auth')->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', Dashboard::class)->name('dashboard');
    Route::get('/wallet', Wallet::class)->name('wallet');
    Route::get('/statements', Statements::class)->name('statements');
    Route::get('/payments', PaymentsIndex::class)->name('payments.index');
    Route::get('/payments/authorize', Authorize::class)->name('payments.authorize');
    Route::get('/payments/captured', Captured::class)->name('payments.captured');
    Route::get('/payments/released', Released::class)->name('payments.released');
    Route::get('/payments/refunds', Refunds::class)->name('payments.refunds');
    Route::get('/payments/{payment}', PaymentShow::class)->name('payments.show');
    Route::get('/profile', Profile::class)->name('profile');
});
