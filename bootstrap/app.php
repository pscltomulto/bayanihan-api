<?php

use App\Exceptions\AdminExceptionRenderer;
use App\Exceptions\ApiExceptionRenderer;
use App\Exceptions\Domain\DomainException;
use App\Http\Middleware\RejectClosedAccount;
use App\Http\Middleware\UseAppSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::group([], base_path('routes/admin.php'));
        },
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum', RejectClosedAccount::class, 'throttle:broadcast-auth']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustHosts(at: fn () => ['^'.preg_quote((string) parse_url((string) config('app.url'), PHP_URL_HOST)).'$'], subdomains: false);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin', 'admin/*', 'horizon', 'horizon/*', 'pulse', 'pulse/*', 'docs', 'docs.*') || $request->routeIs('livewire.update') ? route('admin.login') : null);
        $middleware->redirectUsersTo('/admin');
        $middleware->statefulApi();
        $middleware->api(prepend: [UseAppSession::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );
        Integration::handles($exceptions);
        $exceptions->dontReport(DomainException::class);
        $exceptions->render(new ApiExceptionRenderer);
        $exceptions->render(new AdminExceptionRenderer);
    })->create();
