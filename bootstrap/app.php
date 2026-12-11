<?php

use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        // Cabeceras de seguridad en todas las respuestas, incluidas las de error.
        $middleware->append(SecurityHeaders::class);

        // Revoca la sesión de cuentas desactivadas antes de atender cualquier
        // petición web, incluido el panel y el historial de pedidos.
        $middleware->web(append: [EnsureUserIsActive::class]);

        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);

        // El webhook de Wompi lo llama Wompi (no el navegador): sin token CSRF.
        $middleware->validateCsrfTokens(except: [
            'webhooks/wompi',
        ]);

        // La decisión de analítica y los pedidos ya medidos los escribe el
        // navegador, así que llegan en texto plano. Sin esta exclusión
        // `EncryptCookies` las descarta al no poder descifrarlas: el aviso
        // reaparecería en cada carga y `purchase` se contaría en cada recarga.
        $middleware->encryptCookies(except: [
            'tagq_analytics_consent',
            'tagq_purchase_tracked',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
