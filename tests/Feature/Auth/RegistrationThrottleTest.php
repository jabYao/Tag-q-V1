<?php

namespace Tests\Feature\Auth;

use App\Mail\RegistrationVerificationCode;
use App\Models\ConsentRecord;
use App\Models\RegistrationVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Protección del registro público (P2-06).
 *
 * `POST /register` está limitado a 5 solicitudes por hora por IP y 5 por hora
 * por correo: la sexta recibe 429. El formulario incluye un honeypot oculto:
 * si llega lleno, la respuesta imita el éxito pero no crea verificación, no
 * envía correo y no guarda evidencia de consentimiento.
 */
class RegistrationThrottleTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> */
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

    public function test_la_sexta_solicitud_desde_la_misma_ip_recibe_429(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('register.store'), $this->payload(['email' => "persona{$i}@example.com"]))
                ->assertRedirect(route('register.verify'));
        }

        $this->post(route('register.store'), $this->payload(['email' => 'persona6@example.com']))
            ->assertStatus(429);

        $this->assertSame(5, RegistrationVerification::count(), 'La sexta no crea verificación');
    }

    public function test_la_sexta_solicitud_del_mismo_correo_desde_otra_ip_recibe_429(): void
    {
        Mail::fake();

        // Cada solicitud viene de una IP distinta: solo el límite por correo
        // puede dispararse. Las repetidas fallan la validación de pendiente
        // vigente, pero igual cuentan para el limitador.
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->post(route('register.store'), $this->payload())
                ->assertStatus(302);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.6'])
            ->post(route('register.store'), $this->payload())
            ->assertStatus(429);
    }

    public function test_el_honeypot_no_crea_verificacion_ni_envia_correo_ni_guarda_consentimiento(): void
    {
        Mail::fake();

        $this->post(route('register.store'), $this->payload([
            'website' => 'https://spam.example',
        ]))
            ->assertRedirect(route('register.verify'))
            ->assertSessionHas('status')
            ->assertSessionHas('registration_email', 'ana@example.com');

        $this->assertSame(0, RegistrationVerification::count(), 'El bot no crea verificación');
        $this->assertSame(0, ConsentRecord::count(), 'El bot no deja evidencia de consentimiento');
        $this->assertSame(0, User::count(), 'El bot no crea usuario');
        Mail::assertNothingSent();
    }

    public function test_el_registro_legitimo_sigue_creando_verificacion_y_enviando_correo(): void
    {
        Mail::fake();

        $this->post(route('register.store'), $this->payload())
            ->assertRedirect(route('register.verify'));

        $this->assertSame(1, RegistrationVerification::count());
        Mail::assertSent(RegistrationVerificationCode::class);
    }

    public function test_el_formulario_incluye_el_honeypot_oculto(): void
    {
        $this->get(route('register'))
            ->assertOk()
            ->assertSee('name="website"', false)
            ->assertSee('tabindex="-1"', false)
            ->assertSee('aria-hidden="true"', false);
    }
}
