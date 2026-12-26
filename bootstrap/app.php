<?php

declare(strict_types=1);

use App\Domain\Exceptions\DomainException;
use App\Http\Middleware\AuthenticateTallyConnector;
use App\Http\Middleware\CheckAppVersion;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureCompanyAccess;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'company' => EnsureCompanyAccess::class,
            'role' => EnsureRole::class,
            'account.active' => EnsureAccountActive::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'super.admin' => EnsureSuperAdmin::class,
            'tally.connector' => AuthenticateTallyConnector::class,
        ]);
        $middleware->append(SecurityHeaders::class);
        $middleware->api(prepend: [CheckAppVersion::class]);
        // Company must be resolved (and tenant scope set) before route-model binding.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureCompanyAccess::class);
        // Hostinger shared hosting serves PHP directly, so no proxy is trusted unless TRUSTED_PROXIES lists one.
        // Trusting every proxy let a client fake its IP (rate limits) and the host in reset-password links (security review, Dec 2026).
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));
        if ($proxies !== []) {
            $middleware->trustProxies(at: $proxies);
        }
        $middleware->trustHosts();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();
        $exceptions->shouldRenderJsonWhen($isApi);
        // Business-rule errors are expected user errors (422), not server faults.
        $exceptions->dontReport(DomainException::class);

        $exceptions->render(function (DomainException $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            if ($e->errorCode === 'PLAN_LIMIT') {
                return response()->json(['message' => DomainException::NOT_AVAILABLE, 'code' => 'NOT_AVAILABLE'], 422);
            }

            return response()->json(array_filter([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
                'errors' => $e->errors ?: null,
            ]), 422);
        });
        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            return $isApi($request) ? response()->json(['message' => $e->getMessage(), 'code' => 'VALIDATION_FAILED', 'errors' => $e->errors()], 422) : null;
        });
        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            return $isApi($request) ? response()->json(['message' => 'Unauthenticated.', 'code' => 'UNAUTHENTICATED'], 401) : null;
        });
        $exceptions->render(function (NotFoundHttpException|ModelNotFoundException $e, Request $request) use ($isApi) {
            return $isApi($request) ? response()->json(['message' => 'Not found.', 'code' => 'NOT_FOUND'], 404) : null;
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }
            $code = match ($e->getStatusCode()) {
                403 => 'FORBIDDEN', 409 => 'CONFLICT', 429 => 'RATE_LIMITED', default => 'ERROR',
            };

            return response()->json(['message' => $e->getMessage() ?: 'Error.', 'code' => $code], $e->getStatusCode(), $e->getHeaders());
        });
    })->create();
