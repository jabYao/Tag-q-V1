<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Regresión del verificador para S6 (P2-19): el enlace de restablecimiento
 * usa el host canónico de APP_URL y no el Host / X-Forwarded-Host del request.
 */
class PasswordResetCanonicalHostVerifierRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ResetPassword::$createUrlCallback = null;
        parent::tearDown();
    }

    private function user(string $email = 'cliente@tagq.co'): User
    {
        return User::factory()->create(['role' => 'cliente', 'email' => $email]);
    }

    /**
     * @return array{0: string, 1: MailMessage}
     */
    private function captureViaPost(User $user, array $headers = [], array $server = []): array
    {
        Notification::fake();

        $this->withHeaders($headers)
            ->withServerVariables($server)
            ->post('/recuperar-contrasena', ['email' => $user->email])
            ->assertSessionHas('status');

        $url = null;
        $mail = null;

        Notification::assertSentTo(
            $user,
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification) use ($user, &$url, &$mail): bool {
                $mail = $notification->toMail($user);
                $url = $mail->viewData['url'] ?? null;

                return true;
            },
        );

        $this->assertIsString($url);

        return [$url, $mail];
    }

    public function test_headers_forjados_no_entran_en_el_enlace(): void
    {
        config()->set('app.url', 'https://tagq.co');

        $cases = [
            ['headers' => ['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'https'], 'server' => []],
            ['headers' => [], 'server' => ['HTTP_HOST' => 'evil.example', 'SERVER_NAME' => 'evil.example']],
            ['headers' => ['Forwarded' => 'for=203.0.113.5;host=evil.example;proto=https'], 'server' => []],
        ];

        foreach ($cases as $i => $case) {
            $user = $this->user("forjado{$i}@tagq.co");
            [$url] = $this->captureViaPost($user, $case['headers'], $case['server']);

            $this->assertStringStartsWith('https://tagq.co/restablecer-contrasena/', $url);
            $this->assertStringNotContainsString('evil.example', $url);
            $parts = parse_url($url);
            $this->assertSame('https', $parts['scheme']);
            $this->assertSame('tagq.co', $parts['host']);
            $this->assertArrayNotHasKey('port', $parts);
        }
    }

    public function test_esquema_sigue_app_url_y_no_el_request(): void
    {
        config()->set('app.url', 'http://tagq.co');
        [$httpUrl] = $this->captureViaPost($this->user('http@tagq.co'), headers: [
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Proto' => 'https',
        ]);
        $this->assertStringStartsWith('http://tagq.co/restablecer-contrasena/', $httpUrl);
        $this->assertStringNotContainsString('evil.example', $httpUrl);

        config()->set('app.url', 'https://tagq.co');
        [$httpsUrl] = $this->captureViaPost($this->user('https@tagq.co'), server: [
            'HTTP_HOST' => 'evil.example',
            'HTTPS' => 'off',
            'SERVER_PORT' => '80',
        ]);
        $this->assertStringStartsWith('https://tagq.co/restablecer-contrasena/', $httpsUrl);
        $this->assertStringNotContainsString('evil.example', $httpsUrl);
    }

    public function test_barra_final_en_app_url_no_duplica_la_barra(): void
    {
        foreach (['https://tagq.co/', 'https://tagq.co///'] as $i => $configured) {
            config()->set('app.url', $configured);
            $user = $this->user("barra{$i}@tagq.co");
            $token = Password::createToken($user);

            $url = (new ResetPasswordNotification($token))->toMail($user)->viewData['url'];

            $this->assertStringStartsWith('https://tagq.co/restablecer-contrasena/', $url);
            $this->assertStringNotContainsString('//restablecer', $url);
            $parts = parse_url($url);
            $this->assertSame('/restablecer-contrasena/'.$token, $parts['path']);
            parse_str($parts['query'] ?? '', $query);
            $this->assertSame($user->email, $query['email'] ?? null);
        }
    }

    public function test_token_y_email_correctos_y_el_enlace_restablece_la_password(): void
    {
        config()->set('app.url', 'https://tagq.co');
        $user = $this->user('cliente+promo@tagq.co');

        [$url] = $this->captureViaPost($user, headers: [
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Proto' => 'https',
        ]);

        $parts = parse_url($url);
        $this->assertStringStartsWith('/restablecer-contrasena/', $parts['path']);
        $token = substr($parts['path'], strlen('/restablecer-contrasena/'));
        $this->assertNotSame('', $token);
        parse_str($parts['query'] ?? '', $query);
        $this->assertSame('cliente+promo@tagq.co', $query['email'] ?? null);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $user->email)->count());

        $this->post('/restablecer-contrasena', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'nueva12345',
            'password_confirmation' => 'nueva12345',
        ])->assertRedirect(route('login'))->assertSessionHas('status');

        $this->assertTrue(Hash::check('nueva12345', $user->refresh()->password));
    }

    public function test_create_url_callback_se_sigue_respetando(): void
    {
        config()->set('app.url', 'https://tagq.co');
        $seenSubclass = null;
        $seenParent = null;

        ResetPasswordNotification::createUrlUsing(function ($notifiable, string $token) use (&$seenSubclass): string {
            $seenSubclass = $token;

            return 'https://callback.example/reset/'.$token;
        });

        [$url] = $this->captureViaPost($this->user('callback@tagq.co'), headers: [
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Proto' => 'https',
        ]);
        $this->assertNotNull($seenSubclass);
        $this->assertSame('https://callback.example/reset/'.$seenSubclass, $url);

        ResetPassword::createUrlUsing(function ($notifiable, string $token) use (&$seenParent): string {
            $seenParent = $token;

            return 'https://parent-callback.example/r/'.$token;
        });

        $user = $this->user('parent-callback@tagq.co');
        $token = Password::createToken($user);
        $parentUrl = (new ResetPasswordNotification($token))->toMail($user)->viewData['url'];
        $this->assertSame('https://parent-callback.example/r/'.$token, $parentUrl);
        $this->assertSame($token, $seenParent);
    }

    public function test_app_url_vacia_cae_al_helper_url(): void
    {
        foreach (['', null] as $i => $configured) {
            config()->set('app.url', $configured);
            $user = $this->user("fallback{$i}@tagq.co");

            [$url] = $this->captureViaPost($user);

            $this->assertStringContainsString('/restablecer-contrasena/', $url);
            $this->assertStringNotContainsString('tagq.co/restablecer', $url);
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
            $this->assertSame($user->email, $query['email'] ?? null);
        }
    }

    public function test_flujo_normal_envia_correo_real_con_url_canonica(): void
    {
        config()->set('app.url', 'https://tagq.co');
        $user = $this->user('normal@tagq.co');
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $transport->flush();

        $this->post('/recuperar-contrasena', ['email' => $user->email])
            ->assertSessionHas('status');

        $messages = $transport->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString('https://tagq.co/restablecer-contrasena/', $html);
        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringContainsString('Restablece tu contraseña de Tag q', (string) $email->getSubject());
        $this->assertSame($user->email, $email->getTo()[0]->getAddress());
    }

    public function test_flujo_con_host_malicioso_renderiza_vista_sin_evil(): void
    {
        config()->set('app.url', 'https://tagq.co');
        $user = $this->user('vista@tagq.co');
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $transport->flush();

        $this->withHeaders([
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Proto' => 'https',
        ])->post('/recuperar-contrasena', ['email' => $user->email])
            ->assertSessionHas('status');

        $html = (string) $transport->messages()->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('https://tagq.co/restablecer-contrasena/', $html);
        $this->assertStringNotContainsString('evil.example', $html);
    }

    public function test_flujo_normal_notificacion_y_vista_con_payload_correcto(): void
    {
        config()->set('app.url', 'https://tagq.co');
        $user = $this->user('payload@tagq.co');

        [$url, $mail] = $this->captureViaPost($user);

        $this->assertStringStartsWith('https://tagq.co/restablecer-contrasena/', $url);
        $this->assertSame($user->name, $mail->viewData['name']);
        $this->assertSame(60, $mail->viewData['expiresInMinutes']);
        $this->assertSame('Restablece tu contraseña de Tag q', $mail->subject);
        $html = view('emails.reset-password', $mail->viewData)->render();
        $this->assertStringContainsString('https://tagq.co/restablecer-contrasena/', $html);
        $this->assertStringContainsString($user->name, $html);
    }

    public function test_sin_efectos_globales_en_url_generator_ni_en_livewire(): void
    {
        config()->set('app.url', 'https://tagq.co');
        Notification::fake();
        $user = $this->user('noglobal@tagq.co');

        $this->withHeaders([
            'X-Forwarded-Host' => 'proxy.example',
            'X-Forwarded-Proto' => 'https',
        ])->post('/recuperar-contrasena', ['email' => $user->email])
            ->assertSessionHas('status');

        $this->assertSame('https://tagq.co', config('app.url'));
        $this->assertSame('https://proxy.example/probe', url('/probe'));
        $this->assertSame(
            'https://proxy.example/restablecer-contrasena/tok?email=a%40b.co',
            route('password.reset', ['token' => 'tok', 'email' => 'a@b.co']),
        );

        $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'tag-q-v1-production.up.railway.app',
        ])->get(route('login'))
            ->assertOk()
            ->assertSee('https://tag-q-v1-production.up.railway.app/livewire-', false)
            ->assertDontSee('http://tag-q-v1-production.up.railway.app/livewire-', false);
    }

    public function test_peticiones_rechazadas_no_envian_ni_crean_tokens(): void
    {
        config()->set('app.url', 'https://tagq.co');
        Notification::fake();
        $user = $this->user('rechazado@tagq.co');
        $beforeTokens = DB::table('password_reset_tokens')->count();
        $beforePassword = $user->password;

        $this->withHeaders([
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Proto' => 'https',
        ])->post('/recuperar-contrasena', ['email' => 'no-es-un-correo'])
            ->assertSessionHasErrors('email');
        $this->post('/recuperar-contrasena', ['email' => 'nadie@tagq.co'])
            ->assertSessionHas('status');
        $this->post('/recuperar-contrasena', [])->assertSessionHasErrors('email');

        Notification::assertNothingSent();
        $this->assertSame($beforeTokens, DB::table('password_reset_tokens')->count());
        $this->assertSame($beforePassword, $user->refresh()->password);
    }
}
