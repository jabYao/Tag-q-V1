<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\ResendRegistrationCodeRequest;
use App\Http\Requests\VerifyRegistrationRequest;
use App\Mail\RegistrationVerificationCode;
use App\Models\RegistrationVerification;
use App\Models\User;
use App\Services\ConsentService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RegistrationController extends Controller
{
    /** Clave de sesión que recuerda el correo en proceso de verificación. */
    private const SESSION_EMAIL = 'registration_email';

    /** Token secreto que liga la fila pendiente a esta sesión. */
    private const SESSION_TOKEN = 'registration_token';

    /** Nombre del titular que inició el registro. */
    private const SESSION_NAME = 'registration_name';

    /** Contraseña cifrada del titular; nunca se guarda en la fila. */
    private const SESSION_PASSWORD = 'registration_password';

    /**
     * Formulario público de registro (solo invitados).
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Crea (o reemplaza) la verificación pendiente y envía el código por correo.
     * El usuario NO se crea todavía.
     */
    public function store(RegisterRequest $request): RedirectResponse
    {
        $data = $request->validated();

        // Limpieza segura: si había una verificación expirada para este correo, se descarta.
        RegistrationVerification::query()
            ->where('email', $data['email'])
            ->where('expires_at', '<=', now())
            ->delete();

        $code = $this->generateCode();

        // Solo el hash del token queda en la fila: la fila no puede reclamarse
        // desde otra sesión aunque conozca el correo.
        $token = Str::random(64);

        RegistrationVerification::query()->updateOrCreate(
            ['email' => $data['email']],
            [
                'name' => $data['name'],
                'token' => hash('sha256', $token),
                'code' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(RegistrationVerification::CODE_TTL_MINUTES),
                'last_sent_at' => now(),
            ],
        );

        Mail::to($data['email'])->send(new RegistrationVerificationCode($code));

        // La aceptación se registra antes de crear el usuario, ligada al correo.
        // Al verificar el código se asocia al usuario sin alterar la evidencia.
        app(ConsentService::class)->recordPair(
            ConsentService::SOURCE_REGISTER,
            null,
            null,
            $data['email'],
        );

        // La contraseña viaja cifrada en la sesión: la fila pendiente deja de
        // ser fuente de verdad para la clave de la cuenta.
        $request->session()->put([
            self::SESSION_EMAIL => $data['email'],
            self::SESSION_TOKEN => $token,
            self::SESSION_NAME => $data['name'],
            self::SESSION_PASSWORD => Crypt::encryptString($data['password']),
        ]);

        return redirect()
            ->route('register.verify')
            ->with('status', 'Te enviamos un código de 6 dígitos a tu correo. Revisa tu bandeja (y el spam).');
    }

    /**
     * Muestra el formulario de verificación.
     */
    public function showVerify(Request $request): View|RedirectResponse
    {
        $email = $request->session()->get(self::SESSION_EMAIL);

        if ($email === null) {
            return redirect()->route('register');
        }

        return view('auth.verify-registration', ['email' => $email]);
    }

    /**
     * Valida el código y, si es correcto, crea el User activo con rol cliente.
     * No inicia sesión automáticamente.
     */
    public function verify(VerifyRegistrationRequest $request): RedirectResponse
    {
        $email = $request->session()->get(self::SESSION_EMAIL);
        $token = $request->session()->get(self::SESSION_TOKEN);
        $name = $request->session()->get(self::SESSION_NAME);
        $encryptedPassword = $request->session()->get(self::SESSION_PASSWORD);

        // Sin la sesión que inició el registro no hay titular a quien crear.
        if ($email === null || $token === null || $name === null || $encryptedPassword === null) {
            return redirect()->route('register');
        }

        try {
            $password = Crypt::decryptString($encryptedPassword);
        } catch (DecryptException) {
            return redirect()->route('register');
        }

        // Descartar verificaciones expiradas de este correo antes de buscar.
        RegistrationVerification::query()
            ->where('email', $email)
            ->where('expires_at', '<=', now())
            ->delete();

        // La fila debe pertenecer a esta sesión, no solo al correo.
        $pending = RegistrationVerification::query()
            ->where('email', $email)
            ->where('token', hash('sha256', $token))
            ->first();

        if ($pending === null) {
            return back()->withErrors(['code' => 'El código expiró o no es válido. Solicita uno nuevo.']);
        }

        if ($pending->hasExceededAttempts()) {
            return back()->withErrors(['code' => 'Superaste el número de intentos. Solicita un nuevo código.']);
        }

        if (! Hash::check($request->validated('code'), $pending->code)) {
            $pending->increment('attempts');
            $pending->refresh();

            $message = $pending->hasExceededAttempts()
                ? 'Superaste el número de intentos. Solicita un nuevo código.'
                : 'El código no es correcto.';

            return back()->withErrors(['code' => $message]);
        }

        // Nombre y contraseña salen de la sesión, no de una fila que un tercero
        // pudo haber reemplazado.
        DB::transaction(function () use ($pending, $email, $name, $password) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'role' => 'cliente',
                'is_active' => true,
            ]);

            app(ConsentService::class)->linkToUser($pending->email, $user);

            $pending->delete();
        });

        $request->session()->forget([
            self::SESSION_EMAIL,
            self::SESSION_TOKEN,
            self::SESSION_NAME,
            self::SESSION_PASSWORD,
        ]);

        return redirect()
            ->route('login')
            ->with('status', 'Tu cuenta fue creada correctamente. Ya puedes iniciar sesión.');
    }

    /**
     * Reenvía el código respetando el tiempo de espera y invalidando el anterior.
     */
    public function resend(ResendRegistrationCodeRequest $request): RedirectResponse
    {
        $email = $request->session()->get(self::SESSION_EMAIL);
        $token = $request->session()->get(self::SESSION_TOKEN);

        if ($email === null || $token === null) {
            return redirect()->route('register');
        }

        $pending = RegistrationVerification::query()->where('email', $email)->first();

        if ($pending === null) {
            return redirect()->route('register');
        }

        $secondsUntilResend = $pending->secondsUntilResendAllowed();

        if ($secondsUntilResend > 0) {
            return back()->withErrors([
                'code' => "Espera {$secondsUntilResend} segundos antes de solicitar otro código.",
            ]);
        }

        $code = $this->generateCode();

        // Rotar el token devuelve la fila a esta sesión aunque un tercero la
        // hubiera reemplazado: el código va al correo del titular y solo esta
        // sesión puede consumirlo.
        $pending->update([
            'token' => hash('sha256', $token),
            'code' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(RegistrationVerification::CODE_TTL_MINUTES),
            'last_sent_at' => now(),
        ]);

        Mail::to($email)->send(new RegistrationVerificationCode($code));

        return back()->with('status', 'Te enviamos un nuevo código de 6 dígitos.');
    }

    /**
     * Código numérico de exactamente 6 dígitos, criptográficamente seguro.
     */
    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }
}
