<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S4 / P2-08 — cabeceras de seguridad en todas las respuestas.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_respuestas_incluyen_las_cabeceras_de_seguridad_basicas(): void
    {
        $response = $this->get('/')->assertOk();

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");

        $permissions = (string) $response->headers->get('Permissions-Policy');

        foreach (['camera=()', 'geolocation=()', 'microphone=()', 'payment=()', 'usb=()'] as $directive) {
            $this->assertStringContainsString($directive, $permissions);
        }
    }

    public function test_las_cabeceras_aplican_a_una_respuesta_de_error(): void
    {
        $this->get('/ruta-que-no-existe-'.uniqid())
            ->assertNotFound()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
    }

    public function test_hsts_no_se_envia_fuera_de_produccion(): void
    {
        $this->get('/')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_no_se_envia_en_produccion_por_http(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get('/')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_se_envia_en_produccion_https(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        // Railway termina TLS en su proxy: la petición llega como HTTP con
        // `X-Forwarded-Proto: https`, y `trustProxies('*')` la marca segura.
        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('/')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
