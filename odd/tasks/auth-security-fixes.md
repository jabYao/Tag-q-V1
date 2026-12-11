# Auth y seguridad — correcciones P2

**Objetivo:** corregir P2-20, P2-21, P2-22 y P2-08 de `odd/audits/2026-11-25/auditoria.md`.
**Rama:** `feature/legal-colombia`, publicada en `origin` con CI verde. PR y merge: decisión del dueño.
**Entrega:** commits locales por unidad, con test y suite completa en verde.
**Runner:** `php artisan test` contra PostgreSQL (`tagq_testing`).

## Specs

**S1 (P2-21) — Throttle de login no falsificable.** La clave del limitador no puede depender de `X-Forwarded-For`. Debe incluir el correo y una IP no falsificable (`REMOTE_ADDR`); seis intentos fallidos con IPs falsas distintas para el mismo correo deben quedar bloqueados. La respuesta sigue siendo el mismo mensaje genérico.

**S2 (P2-22) — Verificación de registro no reemplazable por terceros.** Una verificación de registro se liga a la sesión que la solicitó mediante un token aleatorio; otro actor no puede reemplazarla ni crear una cuenta con la contraseña que él eligió. La contraseña no se persiste en la fila de verificación: se guarda en la sesión cifrada y se consume al verificar. Si la sesión no coincide, el código no se acepta.

**S3 (P2-20) — Cambio de correo con contraseña actual.** Decisión del dueño: solo contraseña actual. `PUT /mi-cuenta/datos` exige `current_password` válida cuando el correo enviado difiere del actual; el correo cambia de inmediato, sin código al correo nuevo. Cambiar solo el nombre no exige contraseña. El cambio no toca rol ni contraseña y reinicia `email_verified_at`. Mensajes: `Ingresa tu contraseña actual para cambiar el correo.` y `La contraseña actual no es correcta.` Un valor malformado (array) responde validación, nunca 500.

**S4 (P2-08) — Cabeceras de seguridad.** Respuestas con `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` restrictiva, CSP mínima `frame-ancestors 'none'` y HSTS solo en producción HTTPS. La CSP completa de scripts queda pendiente de una decisión aparte.

## Tasks

| ID | Hallazgo | Ruta | Estado |
|---|---|---|---|
| T1 | P2-21 | inline | ✅ `f50bff9` — RED observado, 779/779 en verde, verificación independiente `pass` |
| T2 | P2-22 | inline | ✅ `69095c0` — RED observado, 785/785 en verde, verificación independiente `pass` |
| T3 | P2-20 | inline | ✅ `c292503` — RED observado, 800/800 en verde, verificación independiente `pass` y rechequeo `pass` |
| T4 | P2-08 | inline | ✅ `a58b1ee` — RED observado, 812/812 en verde, verificación independiente `pass` |

## Log

**L1 — Dueño (2026-11-28):** "P2 de auth/seguridad primero".

**L2 — T1 / P2-21 (2026-11-30):** test RED `test_el_throttle_no_se_evade_rotando_x_forwarded_for` contra `/livewire-*/update` real, con `X-Livewire: true`, `X-Forwarded-For` rotado y `REMOTE_ADDR` fijo. En `bc9f7b5` falló con `The user is authenticated`; con `throttleKey()` sobre `REMOTE_ADDR` pasó. Verificador independiente: `pass`; suite 779/779 (6.251 aserciones). Advisories aceptados: detrás de Railway `REMOTE_ADDR` es el proxy, así que el límite queda por correo; `ConsentService` sigue guardando `request()->ip()` (fuera de S1). Commit `f50bff9`.

**L3 — T2 / P2-22 (2026-11-30):** RED en `bc9f7b5` con dos fallos: la contraseña se persistía en la fila y la sesión de la víctima aceptaba el código del tercero, creando la cuenta con la clave del atacante. Fix: migración `2026_11_30_000000` (`token` nullable, `password` nullable), `store()` guarda solo `sha256(token)` y deja nombre/clave cifrada en sesión, `verify()` exige email+token de sesión y crea el usuario desde la sesión, `resend()` rota el token para reclamar una fila reemplazada. Verificador independiente: `pass` en todas las cláusulas de S2, migración up/down verificada en base aislada. Suite 785/785 (6.318 aserciones), con `RegistrationSessionBindingTest` (5 tests) como regresión. Commit `69095c0`.

**L4 — T3 / P2-20 (2026-11-30):** decisión del dueño: "Solo contraseña actual" (sin código al correo nuevo). RED en `69095c0`: cambiar el correo sin contraseña se aplicaba y la vista no tenía el campo. Fix: `UpdateAccountRequest` exige `current_password` (`requiredIf` sobre `emailChanged()`, regla `current_password`, `bail` contra arrays), `AccountController::update()` aplica solo `name`/`email` y reinicia `email_verified_at`, y la vista agrega el campo vacío con la pista "Solo necesaria si cambias el correo electrónico.". Verificador independiente: `pass`; rechequeo `pass` tras corregir dos 500 con entrada array (`email[]`, `current_password[]`), ahora 302 de validación. Suite 800/800 (6.399 aserciones), con `CustomerAccountEmailChangeSecurityTest` (10 tests). Commit `c292503`.

**L5 — T4 / P2-08 (2026-11-30):** decisión del dueño: "Básicas + CSP mínima". RED en `c292503`: sin `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, CSP ni HSTS. Fix: `SecurityHeaders` global (`$middleware->append`) con `nosniff`, `DENY`, `strict-origin-when-cross-origin`, `camera=(), geolocation=(), microphone=(), payment=(), usb=()` y `frame-ancestors 'none'`; HSTS `max-age=31536000` solo con `isSecure()` y `APP_ENV=production`. Verificador independiente: `pass` en las cláusulas de S4, incluidas páginas autenticadas, 403/404/500, webhook, endpoint Livewire, `/up` y HSTS en producción HTTPS una sola vez. Advisory aceptado: los 413 de `ValidatePostSize` no llevan cabeceras (preexistente; respuesta sin superficie HTML). Suite 812/812 (6.591 aserciones) con `SecurityHeadersTest` (5) y `SecurityHeadersProbeTest` (7). Commit `a58b1ee`.

**L6 — Cierre del bloque (2026-12-10):** push autorizado por el dueño. CI run [48630859907](https://github.com/jabYao/Tag-q-V1/actions/runs/48630859907): `Tests (PostgreSQL)` y `Dusk (E2E)` en `success`. El primer run ([48630247869](https://github.com/jabYao/Tag-q-V1/actions/runs/48630247869)) falló por un defecto del test de T4, no del producto: `SecurityHeadersProbeTest` heredaba `WOMPI_EVENTS_SECRET` de `.env`; en CI, sin secreto, el webhook responde 500 por configuración ausente en lugar del 401 esperado. RED reproducido en local con `WOMPI_EVENTS_SECRET=` (500 vs 401 en la línea 74); fix en `67ef763` fijando `services.wompi.events_secret` dentro del test; suite completa 812/812 (6.591 aserciones) tras el fix. Hallazgos P2-20, P2-21, P2-22 y P2-08 marcados `[x]` en la auditoría.
