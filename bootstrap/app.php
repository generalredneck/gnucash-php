<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a TLS-terminating reverse proxy: list its address(es) (or * for any) so https, host and client IP are read correctly.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        // Everything in the web group (pages, posts, downloads, Livewire) is behind the login.
        $middleware->web(append: [\App\Http\Middleware\RequireLogin::class]);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A POST bigger than PHP's post_max_size arrives with its body (and CSRF token) already dropped.
        // For a receipt upload that is a mistake worth explaining, not an error page.
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, \Illuminate\Http\Request $request) {
            if (! $request->is('transactions/*/receipt')) {
                return null;
            }

            // This middleware runs before the session starts, so a flashed message would be lost: put a fixed code in the URL.
            return redirect()->to(\App\Http\Controllers\ReceiptUploadController::tooLargeRedirectUrl());
        });
    })->create();
