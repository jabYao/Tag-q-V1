<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Enlace de recuperación con el host canónico (P2-19).
 *
 * El correo debe apuntar al host de `APP_URL` (`config('app.url')`), nunca al
 * `Host` / `X-Forwarded-Host` del request: si un atacante solicita el
 * restablecimiento con un host controlado, el token no puede viajar a su
 * servidor cuando la víctima hace clic.
 */
class PasswordResetCanonicalHostTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email = 'cliente@tagq.co'): User
    {
        return User::factory()->create(['role' => 'cliente', 'email' => $email]);
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function requestResetUrl(User $user, array $headers = [], array $server = []): string
    {
        $response = $this->withHeaders($headers)
            ->withServerVariables($server)
            ->post('/recuperar-contrasena', ['email' => $user->email]);

        $response->assertSessionHas('status');

        $captured = null;

        Notification::assertSentTo(
            $user,
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification) use ($user, &$captured): bool {
                $captured = $notification->toMail($user)->viewData['url'] ?? null;

                return true;
            },
        );

        $this->assertIsString($captured, 'El correo debe incluir un enlace de restablecimiento');

        return $captured;
    }

    public function test_x_forwarded_host_malicioso_no_entra_en_el_enlace(): void
    {
        Notification::fake();
        config()->set('app.url', 'https://tagq.co');

        $user = $this->user();

        $url = $this->requestResetUrl($user, headers: [
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Proto' => 'https',
        ]);

        $this->assertStringStartsWith('https://tagq.co/restablecer-contrasena/', $url);
        $this->assertStringNotContainsString('evil.example', $url, 'El host del request no puede construir el enlace');
    }

    public function test_host_del_request_malicioso_tampoco_entra_en_el_enlace(): void
    {
        Notification::fake();
        config()->set('app.url', 'https://tagq.co');

        $user = $this->user();

        $url = $this->requestResetUrl($user, server: ['HTTP_HOST' => 'evil.example']);

        $this->assertStringStartsWith('https://tagq.co/restablecer-contrasena/', $url);
        $this->assertStringNotContainsString('evil.example', $url);
    }

    public function test_el_enlace_usa_esquema_host_y_ruta_del_token_del_config(): void
    {
        config()->set('app.url', 'https://tagq.co/');

        $user = $this->user();
        $token = Password::createToken($user);

        $notification = new ResetPasswordNotification($token);
        $url = $notification->toMail($user)->viewData['url'];

        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);

        $this->assertSame('https', $parts['scheme']);
        $this->assertSame('tagq.co', $parts['host']);
        $this->assertSame('/restablecer-contrasena/'.$token, $parts['path']);
        $this->assertSame($user->email, $query['email'] ?? null);
        $this->assertStringNotContainsString('//restablecer', $url, 'Sin doble barra por la barra final de APP_URL');
    }

    public function test_el_flujo_normal_sigue_enviando_correo_con_el_host_configurado(): void
    {
        Notification::fake();
        config()->set('app.url', 'https://tagq.co');

        $user = $this->user();

        // Sin cabeceras forjadas: el enlace usa el host canónico, no el del request.
        $url = $this->requestResetUrl($user);

        $this->assertStringStartsWith('https://tagq.co/restablecer-contrasena/', $url);
        $this->assertStringContainsString('/restablecer-contrasena/', $url);
        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
    }
}
