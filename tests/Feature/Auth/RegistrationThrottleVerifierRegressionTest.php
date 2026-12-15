<?php

namespace Tests\Feature\Auth;

use App\Mail\RegistrationVerificationCode;
use App\Models\ConsentRecord;
use App\Models\RegistrationVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regresión independiente de S3 (P2-06): rate limit y honeypot del registro.
 *
 * POST /register: 5/hora por IP y 5/hora por correo; la sexta recibe 429.
 * Honeypot `website`: si llega lleno, la respuesta imita el éxito pero no
 * crea verificación, no envía correo y no guarda consentimiento.
 */
class RegistrationThrottleVerifierRegressionTest extends TestCase
{
    use RefreshDatabase;

    private const STATUS = 'Te enviamos un código de 6 dígitos a tu correo. Revisa tu bandeja (y el spam).';

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ana Cliente',
            'email' => 'ana@example.com',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
            'accept_terms' => '1',
            'accept_privacy' => '1',
        ], $overrides);
    }

    private function postAs(string $ip, array $payload)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('register.store'), $payload);
    }

    private function pending(string $email, bool $expired = false): RegistrationVerification
    {
        return RegistrationVerification::create([
            'name' => 'Previa',
            'email' => $email,
            'password' => Hash::make('secreto123'),
            'code' => Hash::make('123456'),
            'attempts' => 0,
            'expires_at' => $expired ? now()->subMinute() : now()->addMinutes(10),
            'last_sent_at' => now(),
        ]);
    }

    private function rowHash(RegistrationVerification $row): string
    {
        return md5(serialize($row->fresh()->getAttributes()));
    }

    public function test_la_sexta_por_ip_es_429_y_no_crea_verificacion(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->postAs('203.0.113.10', $this->payload(['email' => "ip{$i}@example.com"]))
                ->assertRedirect(route('register.verify'));
        }

        $sixth = $this->postAs('203.0.113.10', $this->payload(['email' => 'ip6@example.com']));

        $this->assertSame(429, $sixth->status());
        $this->assertSame(5, RegistrationVerification::count());
        $this->assertNull(RegistrationVerification::query()->where('email', 'ip6@example.com')->first());
        $this->assertSame(10, ConsentRecord::count());
        $this->assertSame(0, User::count());
        Mail::assertSent(RegistrationVerificationCode::class, 5);
    }

    public function test_la_sexta_del_mismo_correo_desde_otra_ip_es_429(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->postAs("198.51.100.{$i}", $this->payload())->assertStatus(302);
        }

        $this->assertSame(429, $this->postAs('198.51.100.6', $this->payload())->status());
    }

    public function test_el_limite_por_correo_ignora_mayusculas(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->postAs("198.51.100.2{$i}", $this->payload(['email' => 'Ana@Example.com']));
        }

        $this->assertSame(429, $this->postAs('198.51.100.30', $this->payload(['email' => 'ANA@EXAMPLE.COM']))->status());
    }

    public function test_honeypot_no_crea_verificacion_consentimiento_ni_correo(): void
    {
        Mail::fake();

        $bot = $this->postAs('203.0.113.21', $this->payload(['email' => 'bot@example.com', 'website' => 'spam']));

        $bot->assertRedirect(route('register.verify'));
        $bot->assertSessionHas('status', self::STATUS);
        $bot->assertSessionHas('registration_email', 'bot@example.com');
        $this->assertSame(0, RegistrationVerification::count());
        $this->assertSame(0, ConsentRecord::count());
        $this->assertSame(0, User::count());
        Mail::assertNothingSent();
    }

    public function test_honeypot_respuesta_identica_al_exito(): void
    {
        Mail::fake();

        $legit = $this->postAs('203.0.113.20', $this->payload(['email' => 'legit@example.com']));
        $legitSnapshot = [$legit->status(), $legit->headers->get('Location'), $legit->getContent(), session('status')];

        $this->flushSession();

        $bot = $this->postAs('203.0.113.21', $this->payload(['email' => 'bot@example.com', 'website' => 'spam']));

        $this->assertSame($legitSnapshot, [$bot->status(), $bot->headers->get('Location'), $bot->getContent(), session('status')]);
        $this->assertSame('bot@example.com', session('registration_email'));
        $this->assertSame(1, RegistrationVerification::count(), 'el honeypot no añade filas');
        $this->assertSame(2, ConsentRecord::count());
        $this->assertSame(0, User::count());
        Mail::assertSent(RegistrationVerificationCode::class, 1);
    }

    public function test_honeypot_no_toca_filas_existentes(): void
    {
        $valid = $this->pending('previa@example.com');
        $expired = $this->pending('vieja@example.com', true);
        $validHash = $this->rowHash($valid);
        $expiredHash = $this->rowHash($expired);

        Mail::fake();

        $this->postAs('203.0.113.22', $this->payload(['email' => 'bot@example.com', 'website' => 'spam']))
            ->assertRedirect(route('register.verify'));

        $this->assertSame($validHash, $this->rowHash($valid));
        $this->assertSame($expiredHash, $this->rowHash($expired));
        $this->assertSame(2, RegistrationVerification::count());
        $this->assertSame(0, ConsentRecord::count());
        Mail::assertNothingSent();
    }

    public function test_el_registro_legitimo_sigue_intacto(): void
    {
        Mail::fake();

        $response = $this->postAs('203.0.113.23', $this->payload());

        $response->assertRedirect(route('register.verify'));
        $response->assertSessionHas('status', self::STATUS);
        $response->assertSessionHas('registration_email', 'ana@example.com');
        $this->assertSame(1, RegistrationVerification::count());
        $this->assertSame(2, ConsentRecord::count());
        $this->assertSame(0, User::count());
        Mail::assertSent(RegistrationVerificationCode::class, 1);
    }

    public function test_el_formulario_trae_el_honeypot_oculto(): void
    {
        $html = $this->get(route('register'))->assertOk()->getContent();

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);

        $inputs = $xpath->query('//input[@name="website"]');
        $this->assertSame(1, $inputs->length);

        $input = $inputs->item(0);
        $this->assertSame('text', $input->getAttribute('type'));
        $this->assertSame('-1', $input->getAttribute('tabindex'));
        $this->assertSame('off', $input->getAttribute('autocomplete'));
        $this->assertSame('true', $input->getAttribute('aria-hidden'));
        $this->assertStringContainsString('hidden', $input->parentNode->getAttribute('class'));
        $this->assertSame('true', $input->parentNode->getAttribute('aria-hidden'));
        $this->assertSame(1, $xpath->query('//label[@for="website"]')->length);
    }

    public function test_el_throttle_va_solo_en_el_post_y_el_limiter_existe(): void
    {
        $post = Route::getRoutes()->getByName('register.store');
        $get = Route::getRoutes()->getByName('register');

        $this->assertContains('throttle:register', $post->gatherMiddleware());
        $this->assertNotContains('throttle:register', $get->gatherMiddleware());
        $this->assertNotNull(RateLimiter::limiter('register'));
    }

    public function test_otra_ip_no_queda_bloqueada(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->postAs('203.0.113.24', $this->payload(['email' => "a{$i}@example.com"]))
                ->assertRedirect(route('register.verify'));
        }

        $this->postAs('203.0.113.25', $this->payload(['email' => 'otra@example.com']))
            ->assertRedirect(route('register.verify'));

        $this->assertNotNull(RegistrationVerification::query()->where('email', 'otra@example.com')->first());
    }

    public function test_los_intentos_invalidos_tambien_cuentan(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->postAs('203.0.113.27', $this->payload([
                'email' => "b{$i}@example.com",
                'password' => 'corta',
                'password_confirmation' => 'corta',
            ]))->assertStatus(302);
        }

        $this->assertSame(429, $this->postAs('203.0.113.27', $this->payload(['email' => 'b6@example.com']))->status());
        $this->assertSame(0, RegistrationVerification::count());
    }

    public function test_la_ventana_se_reinicia_tras_una_hora(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->postAs('203.0.113.26', $this->payload(['email' => "w{$i}@example.com"]));
        }

        $this->assertSame(429, $this->postAs('203.0.113.26', $this->payload(['email' => 'w6@example.com']))->status());

        $this->travel(59)->minutes();
        $this->assertSame(429, $this->postAs('203.0.113.26', $this->payload(['email' => 'w7@example.com']))->status());

        $this->travel(2)->minutes();
        $this->postAs('203.0.113.26', $this->payload(['email' => 'w8@example.com']))
            ->assertRedirect(route('register.verify'));
    }

    public function test_entradas_con_forma_de_array_no_producen_500(): void
    {
        Mail::fake();

        $this->postAs('203.0.113.28', $this->payload(['email' => ['x@example.com']]))
            ->assertStatus(302);

        $this->postAs('203.0.113.29', $this->payload(['website' => ['spam']]))
            ->assertRedirect(route('register.verify'));

        $this->assertSame(0, RegistrationVerification::count());
        Mail::assertNothingSent();
    }
}
