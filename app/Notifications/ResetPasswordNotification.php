<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Enlace de recuperación con la identidad de Tag q.
 *
 * Sustituye el correo genérico de Laravel para que el cliente reciba el
 * mismo tono y la misma marca que el resto de los correos transaccionales.
 */
class ResetPasswordNotification extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $expiresInMinutes = (int) config(
            'auth.passwords.'.config('auth.defaults.passwords').'.expire',
            60,
        );

        return (new MailMessage)
            ->subject('Restablece tu contraseña de Tag q')
            ->view('emails.reset-password', [
                'url' => $this->resetUrl($notifiable),
                'name' => $notifiable->name,
                'expiresInMinutes' => $expiresInMinutes,
            ]);
    }

    /**
     * Construye el enlace sobre el host canónico de `APP_URL`.
     *
     * `url()`/`route()` toman esquema y host del request actual; con
     * `trustProxies` confiando en cualquier proxy, un `X-Forwarded-Host`
     * forjado metía ese host en el enlace y el token podía acabar en el
     * servidor del atacante. El enlace se arma con `config('app.url')` y la
     * ruta relativa del framework.
     */
    protected function resetUrl($notifiable)
    {
        if (static::$createUrlCallback) {
            return call_user_func(static::$createUrlCallback, $notifiable, $this->token);
        }

        $path = route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false);

        $root = rtrim((string) config('app.url'), '/');

        return $root === '' ? url($path) : $root.$path;
    }
}
