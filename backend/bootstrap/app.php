<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // On Laravel Cloud (and behind the Next.js site) every request arrives through a proxy.
        // Trusting it lets Laravel see the real scheme (https) and host, so links and redirects in
        // the admin console stay on https. The address is read from X-Forwarded-For. Because every
        // hop is trusted, a visitor could fake that header, so the per-address rate limits are
        // softer than they look; the per-cart and per-email limits are unaffected. Day 12 tightens this.
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
