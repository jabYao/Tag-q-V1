<?php

namespace App\Providers;

use Cloudinary\Configuration\Configuration;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $url = config('cloudinary.url');
        if ($url) {
            Configuration::instance($url);
        } elseif (config('cloudinary.cloud_name')) {
            Configuration::instance([
                'cloud' => [
                    'cloud_name' => config('cloudinary.cloud_name'),
                    'api_key' => config('cloudinary.api_key'),
                    'api_secret' => config('cloudinary.api_secret'),
                ],
                'url' => ['secure' => true],
            ]);
        }
    }

    /**
     * Limitadores con nombre usados por las rutas.
     */
    private function configureRateLimiting(): void
    {
        // Registro público: 5 solicitudes por hora por IP y 5 por hora por
        // correo. Frena el bombardeo de correos de verificación (cuota de
        // Resend) y la sobrescritura repetida del pendiente de un correo ajeno.
        RateLimiter::for('register', function (Request $request): array {
            $limits = [Limit::perHour(5)->by('ip:'.$request->ip())];

            // Un input con forma de array no es un correo: se ignora la clave
            // por correo en vez de fallar con "Array to string conversion".
            $email = $request->input('email');

            if (is_string($email)) {
                $email = Str::lower(trim($email));

                if ($email !== '') {
                    $limits[] = Limit::perHour(5)->by('email:'.$email);
                }
            }

            return $limits;
        });
    }
}
