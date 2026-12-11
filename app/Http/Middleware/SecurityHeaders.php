<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad para todas las respuestas.
 *
 * - `frame-ancestors 'none'` y `X-Frame-Options: DENY` impiden el clickjacking.
 * - `nosniff` evita que el navegador adivine tipos MIME.
 * - `Referrer-Policy` limita la URL de origen en navegaciones externas.
 * - `Permissions-Policy` desactiva APIs del navegador que el sitio no usa.
 * - HSTS solo en producción y sobre HTTPS: enviarlo por HTTP no protege y
 *   fijarlo en un host de desarrollo rompería el acceso local.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set(
            'Permissions-Policy',
            'camera=(), geolocation=(), microphone=(), payment=(), usb=()',
        );
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        if ($request->isSecure() && app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
