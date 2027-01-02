<?php

declare(strict_types=1);

use App\Console\Commands\InstallCommand;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Http\Middleware\AddContractErrorCodeMiddleware;
use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Http\Middleware\AuthenticateMcpMiddleware;
use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Http\Middleware\EnsureInvitationEnrollmentCompletedMiddleware;
use App\Http\Middleware\EnsureTwoFactorIsEnabledMiddleware;
use App\Http\Middleware\EnsureUserHasPermissionMiddleware;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocaleMiddleware;
use App\Http\Middleware\SetPermissionsTeamFromOrganisationMiddleware;
use App\Http\Middleware\SetSecurityHeadersMiddleware;
use App\Http\Responses\DatabaseUnavailableResponse;
use App\Http\Responses\RenderHttpErrorResponse;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use App\Support\DatabaseRedactingExceptionHandler;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$application = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        apiPrefix: 'api',
        then: function (): void {
            require __DIR__.'/../routes/health.php';

            // The framework registers /up without a name, so Excubia would list its probes as "unnamed".
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if ($route->uri() === 'up') {
                    $route->name('health.up');
                }
            }
            Route::getRoutes()->refreshNameLookups();
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trimStrings(except: ['source_name_confirmation', 'typed_name']);

        $middleware->encryptCookies(except: [
            'appearance',
            'sidebar_state',
            'locale',
            'accessibility_high_contrast',
            'accessibility_reduce_motion',
        ]);

        $middleware->alias([
            'permission' => EnsureUserHasPermissionMiddleware::class,
        ]);

        // API/MCP key auth must run before throttle:instituta-api so authenticated
        // traffic can skip the install limit and use the per-key rate instead.
        // Only prepend before ThrottleRequests: a second prepend for the Redis
        // variant overwrites the map entry and would place auth after the array limiter.
        foreach ([AuthenticateApiKeyMiddleware::class, AuthenticateMcpMiddleware::class] as $authenticateBeforeThrottle) {
            $middleware->prependToPriorityList(
                before: ThrottleRequests::class,
                prepend: $authenticateBeforeThrottle,
            );
        }

        // Global so unmatched API routes and rendered exceptions get their contract code too (#227).
        $middleware->append([AddContractErrorCodeMiddleware::class, SetSecurityHeadersMiddleware::class]);

        $middleware->web(append: [
            EnsureActiveBrowserSessionMiddleware::class,
            // Before permission / Inertia shared props: Spatie team = current organisation.
            SetPermissionsTeamFromOrganisationMiddleware::class,
            HandleAppearance::class,
            SetLocaleMiddleware::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            EnsureInvitationEnrollmentCompletedMiddleware::class,
            EnsureTwoFactorIsEnabledMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Two reset requests for one account at once: the first one stored its token and sends the link.
        // The second is a repeated request, and an error would show that the account exists.
        $isConcurrentPasswordReset = static fn (Throwable $exception): bool => $exception instanceof UniqueConstraintViolationException
            && request()->routeIs('password.email')
            && str_contains($exception->getSql(), config()->string('auth.passwords.'.config()->string('fortify.passwords').'.table'));
        $exceptions->dontReportWhen($isConcurrentPasswordReset);
        $exceptions->render(fn (UniqueConstraintViolationException $exception, Request $request): ?Response => $isConcurrentPasswordReset($exception)
            ? app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => PasswordBroker::RESET_LINK_SENT])->toResponse($request)
            : null);

        // LimitMcpDatabaseWorkMiddleware reports one summary per request instead of every refused statement.
        $exceptions->dontReport(McpDatabaseTimeoutException::class);

        $exceptions->dontFlash(['setup_token', 'secret', 'auth_token', 'target', 'attempt', 'code', 'assertion', 'credential', 'recovery_code', 'typed_name']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (AuthenticationException $exception, Request $request): void {
            // A deleted session row leaves no account for the active-session middleware to inspect.
            if ($request->hasSession() && ! $request->expectsJson()) {
                Inertia::clearHistory();
            }
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            return DatabaseUnavailableResponse::isDisconnect($exception) ? DatabaseUnavailableResponse::render($request) : null;
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            return RenderHttpErrorResponse::render($exception, $request);
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            return RenderHttpErrorResponse::renderUnexpected($exception, $request);
        });

        $exceptions->respond(fn (Response $response, Throwable $exception, Request $request): Response => RenderHttpErrorResponse::forInertia($response, $request));
    })->create();

$application->singleton(ExceptionHandler::class, DatabaseRedactingExceptionHandler::class);

$application->beforeBootstrapping(RegisterProviders::class, static function (Application $app): void {
    $command = PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === $app->basePath('artisan')
        ? (new ArgvInput)->getFirstArgument()
        : null;
    LegacyMcpOAuthEnvironmentService::prepare($app, $command);
});

// Capture externally supplied settings before dotenv loads and Artisan resolves command names.
$runtimeKeys = ['APP_ENV', 'APP_KEY', 'APP_URL', 'DB_CONNECTION', 'DB_URL', 'DB_HOST', 'DB_DATABASE', 'LARAVEL_CLOUD'];
$environment = Env::getRepository();
$application->instance(
    InstallCommand::RUNTIME_CONFIGURATION_BINDING,
    collect($runtimeKeys)->contains(fn (string $key): bool => $environment->has($key)),
);

return $application;
