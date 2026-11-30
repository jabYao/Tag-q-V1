<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isCliente();
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'bail',
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($this->user()?->id),
            ],
            // Cambiar el correo mueve el canal de recuperación de la cuenta:
            // exige la contraseña actual. Cambiar solo el nombre no la pide.
            // `bail` evita que un valor no-string llegue a `current_password`,
            // que llama a `password_verify()` y exige un string.
            'current_password' => [
                'bail',
                'nullable',
                'string',
                Rule::requiredIf(fn (): bool => $this->emailChanged()),
                'current_password',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre es obligatorio.',
            'email.required' => 'El correo es obligatorio.',
            'email.email' => 'Ingresa un correo válido.',
            'email.string' => 'Ingresa un correo válido.',
            'email.unique' => 'Ese correo ya está registrado.',
            'current_password.required' => 'Ingresa tu contraseña actual para cambiar el correo.',
            'current_password.string' => 'La contraseña actual no es válida.',
            'current_password.current_password' => 'La contraseña actual no es correcta.',
        ];
    }

    /**
     * ¿La petición intenta mover la cuenta a otra dirección de correo?
     */
    private function emailChanged(): bool
    {
        $email = $this->input('email');

        // Un valor no-string (por ejemplo `email[]=…`) no es un cambio válido:
        // la regla `email` lo rechaza y aquí no debe convertirse en un error.
        if (! is_string($email)) {
            return false;
        }

        return $email !== '' && $email !== $this->user()?->email;
    }
}
