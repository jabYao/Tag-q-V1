<?php

namespace Tests\Feature\Auth;

use App\Mail\RegistrationVerificationCode;
use App\Models\ConsentRecord;
use App\Models\RegistrationVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S2 (P2-22): la verificación de registro queda ligada a la sesión que la
 * solicitó. La fila no guarda la contraseña y el token no se filtra.
 */
class RegistrationSessionBindingTest extends TestCase
{
    use RefreshDatabase;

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

    /**
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function register(array $overrides = []): array
    {
        $payload = $this->payload($overrides);

        $this->post(route('register.store'), $payload)
            ->assertRedirect(route('register.verify'));

        return [$payload['email'], Mail::sent(RegistrationVerificationCode::class)->last()->code, [
            'registration_email' => session('registration_email'),
            'registration_token' => session('registration_token'),
            'registration_name' => session('registration_name'),
            'registration_password' => session('registration_password'),
        ]];
    }

    private function verify(string $email, string $code, array $session = [])
    {
        return $this->withSession(array_merge([
            'registration_email' => $email,
            'registration_token' => session('registration_token'),
            'registration_name' => session('registration_name'),
            'registration_password' => session('registration_password'),
        ], $session))->post(route('register.verify.submit'), ['code' => $code]);
    }

    public function test_la_fila_no_guarda_la_contrasena_y_el_token_no_se_filtra(): void
    {
        Mail::fake();

        $this->post(route('register.store'), $this->payload());

        $raw = DB::table('registration_verifications')->where('email', 'ana@example.com')->first();
        $rawToken = session('registration_token');
        $rawSession = session('registration_password');

        $this->assertNull($raw->password);
        $this->assertSame(64, strlen((string) $raw->token));
        $this->assertSame(hash('sha256', $rawToken), $raw->token);
        $this->assertNotSame(Mail::sent(RegistrationVerificationCode::class)->last()->code, $raw->code);
        $this->assertStringNotContainsString('secreto123', (string) $rawSession);
        $this->assertSame('secreto123', Crypt::decryptString($rawSession));

        $this->assertStringNotContainsString($rawToken, $this->get(route('register.verify'))->getContent());
        $this->assertStringNotContainsString($rawToken, Mail::sent(RegistrationVerificationCode::class)->last()->render());
        $this->assertStringNotContainsString($rawToken, json_encode($raw, JSON_THROW_ON_ERROR));
    }

    public function test_el_flujo_legitimo_crea_la_cuenta_con_la_clave_elegida(): void
    {
        Mail::fake();

        [$email, $code] = $this->register(['name' => 'Ana Real']);

        $this->verify($email, $code)->assertRedirect(route('login'))->assertSessionHas('status');

        $user = User::where('email', $email)->firstOrFail();

        $this->assertSame('Ana Real', $user->name);
        $this->assertSame('cliente', $user->role);
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check('secreto123', $user->password));
        $this->assertDatabaseMissing('registration_verifications', ['email' => $email]);
        $this->assertSame(2, ConsentRecord::where('email', $email)->where('user_id', $user->id)->count());
        $this->assertNull(session('registration_email'));
        $this->assertNull(session('registration_token'));
        $this->assertNull(session('registration_password'));
    }

    public function test_el_reenvio_reclama_una_fila_reemplazada_tras_expirar(): void
    {
        Mail::fake();

        [$email, , $victim] = $this->register([
            'name' => 'Víctima',
            'password' => 'clave-victima',
            'password_confirmation' => 'clave-victima',
        ]);

        $this->travel(RegistrationVerification::CODE_TTL_MINUTES + 1)->minutes();
        session()->flush();

        $this->post(route('register.store'), $this->payload([
            'name' => 'Tercero',
            'email' => $email,
            'password' => 'clave-tercero',
            'password_confirmation' => 'clave-tercero',
        ]))->assertRedirect(route('register.verify'));

        $attackerCode = Mail::sent(RegistrationVerificationCode::class)->last()->code;

        $this->verify($email, $attackerCode, $victim)->assertSessionHasErrors('code');
        $this->assertDatabaseMissing('users', ['email' => $email]);

        $this->withSession([
            'registration_email' => $email,
            'registration_token' => $victim['registration_token'],
        ])->post(route('register.resend'))->assertSessionHasErrors('code');

        $this->travel(RegistrationVerification::RESEND_COOLDOWN_SECONDS + 1)->seconds();

        $this->withSession([
            'registration_email' => $email,
            'registration_token' => $victim['registration_token'],
        ])->post(route('register.resend'))->assertSessionHasNoErrors();

        $newCode = Mail::sent(RegistrationVerificationCode::class)->last()->code;

        $this->assertNotSame($attackerCode, $newCode);
        $this->verify($email, $attackerCode, $victim)->assertSessionHasErrors('code');
        $this->verify($email, $newCode, $victim)->assertRedirect(route('login'));

        $user = User::where('email', $email)->firstOrFail();

        $this->assertSame('Víctima', $user->name);
        $this->assertTrue(Hash::check('clave-victima', $user->password));
        $this->assertFalse(Hash::check('clave-tercero', $user->password));
    }

    public function test_el_cuerpo_de_la_peticion_no_puede_inyectar_la_sesion(): void
    {
        Mail::fake();

        [$email, $code, $real] = $this->register();

        $this->flushSession();
        $this->post(route('register.verify.submit'), [
            'code' => $code,
            'registration_email' => $email,
            'registration_token' => 'x',
            'registration_name' => 'X',
            'registration_password' => 'x',
        ])->assertRedirect(route('register'));
        $this->assertDatabaseMissing('users', ['email' => $email]);

        $this->flushSession();
        $this->withSession(['registration_email' => $email])
            ->post(route('register.verify.submit'), ['code' => $code])->assertRedirect(route('register'));
        $this->assertDatabaseMissing('users', ['email' => $email]);

        $this->flushSession();
        $this->withSession($real)
            ->post(route('register.verify.submit'), ['code' => $code])->assertRedirect(route('login'));
        $this->assertDatabaseHas('users', ['email' => $email]);
    }

    public function test_el_rechazo_por_sesion_ajena_no_toca_la_fila(): void
    {
        Mail::fake();

        [$email, , $victim] = $this->register([
            'password' => 'clave-victima',
            'password_confirmation' => 'clave-victima',
        ]);

        $this->travel(RegistrationVerification::CODE_TTL_MINUTES + 1)->minutes();
        session()->flush();

        $this->post(route('register.store'), $this->payload([
            'name' => 'Tercero',
            'email' => $email,
            'password' => 'clave-tercero',
            'password_confirmation' => 'clave-tercero',
        ]))->assertRedirect(route('register.verify'));

        $attackerCode = Mail::sent(RegistrationVerificationCode::class)->last()->code;

        $before = DB::table('registration_verifications')->where('email', $email)->first();
        $response = $this->verify($email, $attackerCode, $victim);
        $response->assertSessionHasErrors(['code' => 'El código expiró o no es válido. Solicita uno nuevo.']);
        $after = DB::table('registration_verifications')->where('email', $email)->first();

        $this->assertSame(json_encode($before), json_encode($after));
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }
}
