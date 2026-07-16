<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CapturePaymentController;
use App\Http\Controllers\Api\DepositController;
use App\Http\Controllers\Api\HoldController;
use App\Http\Controllers\Api\RefundController;
use App\Http\Controllers\Api\ReleaseEscrowController;
use App\Http\Controllers\Api\ReversalController;
use App\Http\Controllers\Api\StatementController;
use App\Http\Controllers\Api\TransferController;
use App\Http\Controllers\Api\VoidAuthorizationController;
use App\Http\Controllers\Api\WithdrawController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/wallet/statement', [StatementController::class, 'show']);

    Route::middleware('idempotency')->group(function (): void {
        Route::post('/wallet/deposit', [DepositController::class, 'store']);
        Route::post('/wallet/withdraw', [WithdrawController::class, 'store']);
        Route::post('/wallet/transfer', [TransferController::class, 'store']);
        Route::post('/payments/authorize', [HoldController::class, 'authorizePayment']);
        Route::post('/payments/{payment}/capture', [CapturePaymentController::class, 'store']);
        Route::post('/payments/{payment}/release', [ReleaseEscrowController::class, 'store']);
        Route::post('/payments/{payment}/refund', [RefundController::class, 'store']);
        Route::post('/payments/{payment}/void', [VoidAuthorizationController::class, 'store']);
        Route::post('/ledger/transactions/{transaction}/reverse', [ReversalController::class, 'store']);
    });
});
