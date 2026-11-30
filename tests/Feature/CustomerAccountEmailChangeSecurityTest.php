<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S3 / P2-20 — el cambio de correo exige la contraseña actual y no envía código
 * (decisión del dueño: "solo contraseña actual").
 */
class CustomerAccountEmailChangeSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function cliente(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'cliente',
            'name' => 'Carla Cliente',
            'email' => 'carla@tagq.co',
            'password' => 'original123',
        ], $attributes));
    }

    private function rowHash(User $user): string
    {
        return md5(serialize((array) DB::table('users')->where('id', $user->id)->first()));
    }

    public function test_el_cambio_de_correo_sin_contrasena_falla_y_no_toca_la_fila(): void
    {
        Mail::fake();
        $cliente = $this->cliente();
        $antes = $this->rowHash($cliente);

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Atacante',
                'email' => 'atacante@evil.test',
            ])
            ->assertSessionHasErrors([
                'current_password' => 'Ingresa tu contraseña actual para cambiar el correo.',
            ]);

        $this->assertSame($antes, $this->rowHash($cliente), 'La fila cambió en un intento rechazado.');
        $this->assertSame('carla@tagq.co', $cliente->refresh()->email);
        $this->assertSame('Carla Cliente', $cliente->name);
        Mail::assertNothingSent();
    }

    public function test_el_cambio_de_correo_con_contrasena_incorrecta_falla(): void
    {
        Mail::fake();
        $cliente = $this->cliente();
        $antes = $this->rowHash($cliente);

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Cliente',
                'email' => 'atacante@evil.test',
                'current_password' => 'equivocada',
            ])
            ->assertSessionHasErrors([
                'current_password' => 'La contraseña actual no es correcta.',
            ]);

        $this->assertSame($antes, $this->rowHash($cliente));
        $this->assertSame('carla@tagq.co', $cliente->refresh()->email);
        Mail::assertNothingSent();
    }

    public function test_el_cambio_con_contrasena_correcta_es_inmediato_y_sin_correo(): void
    {
        Mail::fake();
        $cliente = $this->cliente();
        $hash = $cliente->password;

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Nueva',
                'email' => 'nueva@tagq.co',
                'current_password' => 'original123',
            ])
            ->assertRedirect(route('customer.account.edit'))
            ->assertSessionHasNoErrors();

        $cliente->refresh();
        $this->assertSame('nueva@tagq.co', $cliente->email);
        $this->assertSame('Carla Nueva', $cliente->name);
        $this->assertSame('cliente', $cliente->role);
        $this->assertSame($hash, $cliente->password);
        $this->assertNull($cliente->email_verified_at);
        Mail::assertNothingSent();
    }

    public function test_cambiar_solo_el_nombre_no_exige_contrasena_ni_borra_la_verificacion(): void
    {
        Mail::fake();
        $cliente = $this->cliente();
        $verificado = $cliente->email_verified_at;
        $this->assertNotNull($verificado);

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Renombrada',
                'email' => 'carla@tagq.co',
            ])
            ->assertRedirect(route('customer.account.edit'))
            ->assertSessionHasNoErrors();

        $cliente->refresh();
        $this->assertSame('Carla Renombrada', $cliente->name);
        $this->assertSame('carla@tagq.co', $cliente->email);
        $this->assertEquals($verificado, $cliente->email_verified_at);
        Mail::assertNothingSent();
    }

    public function test_el_payload_no_puede_cambiar_rol_ni_contrasena(): void
    {
        $cliente = $this->cliente();
        $hash = $cliente->password;

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Nueva',
                'email' => 'nueva@tagq.co',
                'current_password' => 'original123',
                'role' => 'admin',
                'password' => 'nueva12345',
                'password_confirmation' => 'nueva12345',
                'email_verified_at' => now()->toDateTimeString(),
                'is_active' => false,
            ])
            ->assertRedirect(route('customer.account.edit'))
            ->assertSessionHasNoErrors();

        $cliente->refresh();
        $this->assertSame('cliente', $cliente->role);
        $this->assertSame($hash, $cliente->password);
        $this->assertTrue(Hash::check('original123', $cliente->password));
        $this->assertNull($cliente->email_verified_at);
        $this->assertTrue((bool) $cliente->is_active);
    }

    public function test_la_contrasena_de_otro_usuario_no_autoriza_el_cambio(): void
    {
        $cliente = $this->cliente();
        $this->cliente(['email' => 'otro@tagq.co', 'password' => 'otro12345']);

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Cliente',
                'email' => 'atacante@evil.test',
                'current_password' => 'otro12345',
            ])
            ->assertSessionHasErrors([
                'current_password' => 'La contraseña actual no es correcta.',
            ]);

        $this->assertSame('carla@tagq.co', $cliente->refresh()->email);
    }

    public function test_la_contrasena_vacia_cuenta_como_ausente(): void
    {
        $cliente = $this->cliente();

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Cliente',
                'email' => 'atacante@evil.test',
                'current_password' => '',
            ])
            ->assertSessionHasErrors([
                'current_password' => 'Ingresa tu contraseña actual para cambiar el correo.',
            ]);

        $this->assertSame('carla@tagq.co', $cliente->refresh()->email);

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Renombrada',
                'email' => 'carla@tagq.co',
                'current_password' => '',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Carla Renombrada', $cliente->refresh()->name);
    }

    public function test_mayusculas_son_un_cambio_y_los_espacios_se_normalizan(): void
    {
        $cliente = $this->cliente();

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Cliente',
                'email' => 'CARLA@TAGQ.CO',
            ])
            ->assertSessionHasErrors(['current_password']);
        $this->assertSame('carla@tagq.co', $cliente->refresh()->email);

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Cliente',
                'email' => 'CARLA@TAGQ.CO',
                'current_password' => 'original123',
            ])
            ->assertSessionHasNoErrors();
        $cliente->refresh();
        $this->assertSame('CARLA@TAGQ.CO', $cliente->email);
        $this->assertNull($cliente->email_verified_at);

        $otro = $this->cliente(['email' => 'carla2@tagq.co']);
        $this->actingAs($otro)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Dos',
                'email' => '  carla2@tagq.co  ',
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('carla2@tagq.co', $otro->refresh()->email);
    }

    public function test_el_enlace_de_recuperacion_sigue_al_correo_nuevo(): void
    {
        Mail::fake();
        $cliente = $this->cliente();

        $this->actingAs($cliente)
            ->put(route('customer.account.update'), [
                'name' => 'Carla Cliente',
                'email' => 'nueva@tagq.co',
                'current_password' => 'original123',
            ])
            ->assertSessionHasNoErrors();

        $this->post(route('logout'));
        $this->post(route('password.email'), ['email' => 'nueva@tagq.co']);

        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'nueva@tagq.co']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'carla@tagq.co']);
    }

    public function test_la_vista_muestra_el_campo_vacio_y_nunca_el_hash(): void
    {
        $cliente = $this->cliente();
        $html = $this->actingAs($cliente)
            ->get(route('customer.account.edit'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'name="current_password"'));
        preg_match('/<input\b[^>]*name="current_password"[^>]*>/s', $html, $campo);
        $this->assertNotEmpty($campo, 'No se renderizó el campo current_password.');
        $this->assertStringContainsString('type="password"', $campo[0]);
        $this->assertStringNotContainsString('value=', $campo[0]);
        $this->assertStringContainsString('Solo necesaria si cambias el correo electrónico.', $html);
        $this->assertStringNotContainsString($cliente->password, $html);
        $this->assertStringNotContainsString('name="password"', $html);
    }
}
