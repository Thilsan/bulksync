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
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->appendToGroup('web', \App\Http\Middleware\CheckActive::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\LogUserActivity::class);
        $middleware->alias(['super-admin' => \App\Http\Middleware\SuperAdmin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            // The photoshoot upload page talks to its routes with fetch(); a
            // validation error there has to come back as JSON the page can show,
            // not as a redirect to an HTML page.
            fn (Request $request) => $request->is('api/*')
                || ($request->is('photo-uploads', 'photo-uploads/*') && $request->expectsJson()),
        );
    })->create();
