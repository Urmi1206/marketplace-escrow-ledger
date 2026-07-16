<?php

declare(strict_types=1);

use App\Exceptions\CurrencyMismatchException;
use App\Exceptions\DuplicateIdempotencyKeyException;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidPaymentStateException;
use App\Exceptions\InvalidTransactionStateException;
use App\Exceptions\LedgerMismatchException;
use App\Exceptions\UnauthorizedWalletAccessException;
use App\Http\Middleware\IdempotencyMiddleware;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'idempotency' => IdempotencyMiddleware::class,
        ]);

        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/dashboard');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $wantsApiJson = static fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($wantsApiJson);

        $exceptions->render(function (ValidationException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            /** @var array<string, list<string>> $errors */
            $errors = $exception->errors();

            return ApiResponse::error(
                'Validation failed.',
                $errors,
                422,
            );
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Unauthenticated.',
                null,
                401,
            );
        });

        $exceptions->render(function (AuthorizationException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'This action is unauthorized.',
                null,
                403,
            );
        });

        $exceptions->render(function (ModelNotFoundException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error('Resource not found.', null, 404);
        });

        $exceptions->render(function (InsufficientFundsException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Insufficient funds.',
                ['amount' => [$exception->getMessage() !== '' ? $exception->getMessage() : 'Insufficient available balance.']],
                422,
            );
        });

        $exceptions->render(function (CurrencyMismatchException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Currency mismatch.',
                ['currency' => [$exception->getMessage() !== '' ? $exception->getMessage() : 'Currency mismatch.']],
                422,
            );
        });

        $exceptions->render(function (LedgerMismatchException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Ledger mismatch.',
                null,
                400,
            );
        });

        $exceptions->render(function (DuplicateIdempotencyKeyException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Duplicate idempotency key.',
                null,
                409,
            );
        });

        $exceptions->render(function (UnauthorizedWalletAccessException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Unauthorized wallet access.',
                null,
                403,
            );
        });

        $exceptions->render(function (InvalidPaymentStateException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Invalid payment state.',
                ['payment' => [$exception->getMessage() !== '' ? $exception->getMessage() : 'Invalid payment state.']],
                422,
            );
        });

        $exceptions->render(function (InvalidTransactionStateException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Invalid transaction state.',
                ['transaction' => [$exception->getMessage() !== '' ? $exception->getMessage() : 'Invalid transaction state.']],
                422,
            );
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            $previous = $exception->getPrevious();

            if ($previous instanceof ModelNotFoundException) {
                return ApiResponse::error('Resource not found.', null, 404);
            }

            return ApiResponse::error('Endpoint not found.', null, 404);
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            return ApiResponse::error(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'HTTP error.',
                null,
                $exception->getStatusCode()
            );
        });

        $exceptions->render(function (Throwable $exception, Request $request) use ($wantsApiJson) {
            if (! $wantsApiJson($request)) {
                return null;
            }

            $message = config('app.debug') ? $exception->getMessage() : 'An unexpected error occurred.';
            $errors = config('app.debug') ? [
                'exception' => get_class($exception),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => explode("\n", $exception->getTraceAsString()),
            ] : null;

            return ApiResponse::error($message, $errors, 500);
        });
    })->create();
