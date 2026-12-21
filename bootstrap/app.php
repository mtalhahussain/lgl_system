<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        channels: __DIR__.'/../routes/channels.php',
        then: function () {
            \Illuminate\Support\Facades\Route::group([], __DIR__.'/../routes/biometric.php');
            \Illuminate\Support\Facades\Route::group([], __DIR__.'/../routes/webhooks.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
        ]);
        $middleware->appendToGroup('web', \App\Http\Middleware\ApplyBranchContext::class);
        // Resolve the branch before route model binding, so records of other branches are not found.
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\ApplyBranchContext::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Adding branch-owned records while Admin views All branches.
        $exceptions->render(function (\App\Exceptions\BranchSelectionRequired $e, \Illuminate\Http\Request $request) {
            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage()], 409)
                : back()->withInput($request->except(['_token', 'password', 'password_confirmation']))->with('error', $e->getMessage());
        });
    })->create();
