<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * S4 / P2-08 — cabeceras de seguridad en todas las respuestas.
 *
 * Complementa `SecurityHeadersTest` con rutas y roles que el test original no
 * cubre: panel del cliente y del admin, 403, webhook de Wompi, endpoint de
 * Livewire, respuesta 500 y la matriz completa de HSTS.
 */
class SecurityHeadersProbeTest extends TestCase
{
    use RefreshDatabase;

    private function assertSecurityHeaders($response, string $context): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertSame("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'), $context);
        $this->assertSame(
            'camera=(), geolocation=(), microphone=(), payment=(), usb=()',
            $response->headers->get('Permissions-Policy'),
            $context,
        );

        foreach (['x-content-type-options', 'x-frame-options', 'referrer-policy', 'content-security-policy', 'permissions-policy'] as $header) {
            $this->assertCount(1, $response->baseResponse->headers->all($header), "$context: $header duplicada");
        }
    }

    public function test_las_cabeceras_estan_en_paginas_publicas_y_errores(): void
    {
        $this->assertSecurityHeaders($this->get('/'), 'home');

        $login = $this->get('/login');
        $login->assertOk();
        $this->assertSecurityHeaders($login, 'login');

        $notFound = $this->get('/ruta-inexistente-probe-'.uniqid());
        $notFound->assertNotFound();
        $this->assertSecurityHeaders($notFound, '404');

        $health = $this->get('/up');
        $health->assertOk();
        $this->assertSecurityHeaders($health, '/up');
    }

    public function test_las_cabeceras_estan_en_paginas_autenticadas_y_403(): void
    {
        $cliente = User::factory()->create(['role' => 'cliente', 'is_active' => true]);
        $this->assertSecurityHeaders($this->actingAs($cliente)->get('/mi-cuenta'), 'cliente');

        $forbidden = $this->actingAs($cliente)->get('/admin');
        $forbidden->assertForbidden();
        $this->assertSecurityHeaders($forbidden, '403');

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->assertSecurityHeaders($this->actingAs($admin)->get('/admin'), 'admin');

        $empleado = User::factory()->create(['role' => 'empleado', 'is_active' => true]);
        $this->assertSecurityHeaders($this->actingAs($empleado)->get('/admin/pedidos'), 'empleado');
    }

    public function test_las_cabeceras_estan_en_webhook_y_endpoint_de_livewire(): void
    {
        // Secreto explícito: el test no debe depender de que `.env` lo defina.
        // Sin secreto el webhook responde 500 por configuración ausente, y esa
        // respuesta no ejercita el camino 401 que este test verifica.
        config(['services.wompi.events_secret' => 'probe-events-secret']);

        $webhook = $this->postJson('/webhooks/wompi', ['event' => 'transaction.updated', 'data' => []]);
        $webhook->assertStatus(401);
        $this->assertSecurityHeaders($webhook, 'webhook Wompi');

        $updateUri = collect(app('router')->getRoutes())
            ->first(fn ($route) => str_contains($route->uri(), 'livewire') && str_ends_with($route->uri(), '/update'))
            ->uri();

        $livewire = $this->withHeaders(['X-Livewire' => 'true'])->postJson('/'.$updateUri, []);
        $livewire->assertStatus(404);
        $this->assertSecurityHeaders($livewire, 'endpoint Livewire');
    }

    public function test_una_respuesta_500_tambien_lleva_las_cabeceras(): void
    {
        Route::get('/__probe/boom', function () {
            throw new \RuntimeException('boom');
        });

        $response = $this->get('/__probe/boom');
        $response->assertStatus(500);
        $this->assertSecurityHeaders($response, '500');
    }

    public function test_hsts_no_se_envia_en_testing_ni_sin_produccion(): void
    {
        $this->withHeaders(['X-Forwarded-Proto' => 'https'])->get('/')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_no_se_envia_en_produccion_por_http(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get('/')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_se_envia_en_produccion_https_una_sola_vez(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $response = $this->withHeaders(['X-Forwarded-Proto' => 'https'])->get('/');
        $response->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $this->assertCount(1, $response->baseResponse->headers->all('strict-transport-security'));

        $this->get('/no-existe-probe-hsts')
            ->assertNotFound()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

        $this->get('/up')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
