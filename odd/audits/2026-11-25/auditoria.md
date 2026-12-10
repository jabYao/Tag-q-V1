# Auditoría de código — Tag Q

**Fecha:** 2026-11-25
**Commit auditado:** `f6d7f3c` (`main`, post-merge PR #2)
**Alcance:** 94 rutas, 83 archivos PHP (`app/`), 72 vistas Blade, JS del storefront, `config/`, `database/`, `.github/workflows/`, `railway.json`.
**Estado:** COMPLETA — pasadas 1–7 de 7 completadas. 34 hallazgos (1 P0 condicional, 3 P1, 11 P2, 19 P3). Verificación dinámica: 7 hallazgos reproducidos (6 con pruebas PHPUnit temporales, P3-30 en navegador) y matriz de 78 rutas × 4 roles; suite base 778/778 en verde. Responsive: 54 combinaciones página×viewport medidas a 360/768/1280. **4 hallazgos P2 corregidos localmente** (`f50bff9`, `69095c0`, `c292503`, `a58b1ee`), pendientes de push y CI verde.

## Criterios de severidad

| Nivel | Definición |
|---|---|
| **P0** | Explotable sin autenticación o pérdida directa e irreversible de dinero/datos. |
| **P1** | Escalada de privilegios o pérdida de dinero con precondición razonable. |
| **P2** | Defecto real con impacto limitado o mitigable por configuración/operación. |
| **P3** | Higiene, documentación o riesgo bajo; no bloquea operación. |

Una marca `[x]` en un hallazgo significa **corregido con test pasando y CI verde**, no "revisado".

---

## Resumen

| ID | Sev | Área | Título | Estado |
|---|---|---|---|---|
| P0-18 | P0 (cond.) | Autenticación | Rutas `_dusk/login/{id}` activas si `APP_ENV` no es `production` | [ ] |
| P1-01 | P1 | Autorización | Empleado puede disparar un reembolso Wompi por la ruta de cancelación | [ ] |
| P1-02 | P1 | Pagos | El panel puede marcar `pagado` un pedido Wompi sin webhook | [ ] |
| P1-03 | P1 | Pagos | Pago aprobado después del cierre por TTL: cobrado, cancelado, sin reembolso | [ ] |
| P2-04 | P2 | Inventario | Pedidos contraentrega abandonados reservan stock para siempre | [ ] |
| P2-05 | P2 | Checkout | Sin idempotencia ni bloqueo de doble envío | [ ] |
| P2-06 | P2 | Registro | Registro público sin rate limit: bombardeo de correos | [ ] |
| P2-07 | P2 | Dependencias | Livewire 4.4.6, Laravel 13.33.0, Symfony 8.1.7 y Vite 8.3.1 con avisos | [ ] |
| P2-08 | P2 | Cabeceras | Sin CSP, `X-Frame-Options`/`frame-ancestors` ni HSTS | [x] |
| P2-09 | P2 | Concurrencia | `OrderStatusService::transition` sin lock puede revivir un pedido cancelado | [ ] |
| P3-10 | P3 | Proxy | `trustProxies('*')` y `redirectUrl` construido desde el request | [ ] |
| P3-11 | P3 | Webhook | Referencia desconocida en `transaction.updated` responde 404 y provoca reintentos | [ ] |
| P3-12 | P3 | Documentación | `AGENTS.md` declara Laravel 11; el proyecto usa Laravel 13.33 | [ ] |
| P3-13 | P3 | Rutas | `admin/products` y `admin/productos` duplican el mismo resource | [ ] |
| P3-14 | P3 | Registro | Enumeración de correos por mensaje `unique` | [ ] |
| P3-15 | P3 | Login | Throttle por email+IP, no por IP | [ ] |
| P3-16 | P3 | Webhook | Sin whitelist de `event`: cualquier evento firmado no-refund se trata como transacción | [ ] |
| P3-17 | P3 | Reembolsos | `fee_in_cents = 0` en el payload V2: verificar en producción | [ ] |
| P2-19 | P2 | Autenticación | El enlace de recuperación se construye con el Host del request (mitigado por el borde de Railway) | [ ] |
| P2-20 | P2 | Cuenta | Cambio de correo sin verificación ni contraseña actual | [x] |
| P2-21 | P2 | Autenticación | El throttle de login se salta rotando `X-Forwarded-For` | [x] |
| P2-22 | P2 | Registro | Reemplazo de una verificación expirada: cuenta creada con contraseña ajena | [x] |
| P3-23 | P3 | Webhook | `/resend/webhook` sin secreto: acepta eventos arbitrarios sin firma | [ ] |
| P3-24 | P3 | Registro | Correos con distinta capitalización crean cuentas distintas | [ ] |
| P3-25 | P3 | Contraseñas | Política débil: mínimo 8, sin máximo ni verificación de filtraciones | [ ] |
| P3-26 | P3 | Sesión | `SESSION_SECURE_COOKIE` y `SESSION_ENCRYPT` sin documentar para producción | [ ] |
| P3-27 | P3 | Cuenta | Acciones sensibles sin re-autenticación (`password.confirm`) | [ ] |
| P3-28 | P3 | Autorización | El binding corre antes del rol: 403 vs 404 enumera recursos del panel | [ ] |
| P2-29 | P2 | Storefront | La imagen de la categoría «Niños» en la home responde 404 en Cloudinary | [ ] |
| P3-30 | P3 | Analítica | El evento de la página donde se acepta el consentimiento se pierde | [ ] |
| P3-31 | P3 | Legal | El consentimiento de registro se guarda antes de verificar el correo y se liga a todos los registros de ese correo | [ ] |
| P3-32 | P3 | Infraestructura | Producción sirve con `php artisan serve`: un solo proceso, sin concurrencia real | [ ] |
| P3-33 | P3 | Observabilidad | Los logs van a `storage/logs/laravel.log` (disco efímero, sin rotación) salvo `LOG_STACK=stderr` | [ ] |
| P3-34 | P3 | Despliegue | `ProductionSeeder` pisa contraseña, nombre y rol del admin en cada deploy | [ ] |

---

### Correcciones aplicadas (CI verde)

Cuatro hallazgos P2 de auth/seguridad corregidos con test RED→GREEN y verificación independiente, en commits sobre `feature/legal-colombia`, publicados y con CI verde (run [48630859907](https://github.com/jabYao/Tag-q-V1/actions/runs/48630859907): `Tests (PostgreSQL)` y `Dusk (E2E)` en `success`).

| Hallazgo | Commit | Prueba de regresión | Suite del commit |
|---|---|---|---|
| P2-21 | `f50bff9` | `LoginTest::test_el_throttle_no_se_evade_rotando_x_forwarded_for` | 779/779 |
| P2-22 | `69095c0` | `RegistrationSessionBindingTest` (5) + `RegistrationTest` | 785/785 |
| P2-20 | `c292503` | `CustomerAccountEmailChangeSecurityTest` (10) + `CustomerAccountTest` | 800/800 |
| P2-08 | `a58b1ee` | `SecurityHeadersTest` (5) + `SecurityHeadersProbeTest` (7) | 812/812 |

El primer run de CI falló por un defecto del test nuevo, no del producto: `SecurityHeadersProbeTest` heredaba `WOMPI_EVENTS_SECRET` de `.env` y en CI, sin secreto, el webhook responde 500 (configuración ausente) en lugar del 401 esperado. Corregido en `67ef763` fijando el secreto dentro del test; se reprodujo el fallo localmente sin secreto y la suite completa volvió a verde (812/812).

Decisiones y evidencia detallada: `odd/tasks/auth-security-fixes.md`.

## Pasada 1 — Dinero y stock

### P1-01 · Empleado puede disparar un reembolso Wompi por la ruta de cancelación

**Archivos:** `routes/web.php:114-126`, `app/Http/Controllers/Admin/OrderController.php:167-197`, `app/Services/OrderCancellationService.php:88-100`.

**Evidencia:** la ruta `admin.orders.cancel` está en el grupo `role:admin,empleado`, mientras `admin.orders.refund` está en el grupo `role:admin`. Pero `OrderCancellationService::cancel()` delega al reembolso cuando el pedido está `pagado` y es Wompi:

```php
if ((string) $snapshot->status === self::ORDER_PAID && $this->isWompi($snapshot)) {
    return $this->refund($snapshot);
}
```

**Impacto:** el botón de cancelar se oculta en la vista para un Wompi pagado (`canCancel()` devuelve false), pero un empleado autenticado puede enviar `PATCH /admin/orders/{order}/cancel` con su token CSRF y disparar la solicitud de reembolso. La separación de roles queda solo en la interfaz.

**Reproducido:** prueba temporal con un empleado autenticado y un pedido Wompi `pagado`; Wompi recibió `POST https://sandbox.wompi.co/v1/refunds`.

**Fix propuesto:** validar rol en el controlador/servicio antes de delegar al reembolso, o separar la operación "cancelar" de "cancelar y reembolsar" con permiso admin explícito. Test de regresión: empleado recibe 403 y el pedido no cambia.

### P1-02 · El panel puede marcar `pagado` un pedido Wompi sin webhook

**Archivos:** `routes/web.php:114-126`, `app/Http/Controllers/Admin/OrderController.php:110-129`, `app/Services/OrderStatusService.php:76-84,109-138`, `resources/views/admin/orders/show.blade.php:183-200`.

**Evidencia:** `updateStatus` acepta cualquier estado de `STATUSES`; `transition()` permite `pendiente_de_pago → pagado` para cualquier método de pago. No hay comprobación de `payment_method` ni de `wompi_transaction_id`, ni registro de override manual.

**Impacto:** admin o empleado pueden declarar pagado un pedido Wompi que nunca fue cobrado y despacharlo. El webhook es la fuente autoritativa según la propia documentación del servicio, pero el panel la puede saltar sin rastro.

**Reproducido:** un empleado envió `PATCH admin/orders/{order}/status` con `pagado` sobre un pedido Wompi en `pendiente_de_pago`; el estado cambió a `pagado` sin webhook ni transacción.

**Fix propuesto:** bloquear `pendiente_de_pago → pagado` para `payment_method = wompi` salvo override explícito (admin + motivo + log). Test: empleado no puede; admin solo con override registrado.

### P1-03 · Pago aprobado después del cierre por TTL: cobrado, cancelado, sin reembolso ni alerta

**Archivos:** `app/Services/WompiService.php:496-527,1074-1093,1011-1023`, `app/Console/Commands/ExpirePendingWompiOrders.php:16-24`.

**Evidencia:** `expirePendingOrders()` cancela los Wompi en `pendiente_de_pago` al superar `WOMPI_PENDING_TTL_MINUTES` (30 por defecto) y restaura stock. Si el evento `APPROVED` llega después, `applyTransactionStatus()` ve un estado distinto de `pendiente_de_pago` y devuelve `ignored`; el docblock del comando lo reconoce: "si el pago aprobado llega después del cierre, el webhook lo ignora".

**Impacto:** con PSE/Nequi, cuya confirmación puede tardar más que la TTL, el cliente queda cobrado con el pedido cancelado y el stock liberado. No hay reembolso automático, alerta ni caso en la conciliación: el dinero entra y el pedido no existe. Riesgo de contracargo y de doble venta del mismo stock.

**Reproducido:** pedido Wompi con `created_at` de hace una hora, `expirePendingOrders()` lo dejó `cancelado`, y el webhook `APPROVED` posterior respondió 200. Estado final: `status = cancelado`, `refund_status = NULL`, `wompi_transaction_id = tx_late_1`. El cobro queda registrado y sin reembolso.

**Fix propuesto:** al recibir `APPROVED` sobre un pedido cancelado, marcar "pago huérfano", notificar al admin y ofrecer reembolso inmediato; o consultar el estado real en Wompi antes de expirar; o ampliar la TTL por método. Requiere decisión de negocio.

### P2-04 · Pedidos contraentrega abandonados reservan stock para siempre

**Archivos:** `app/Services/CheckoutService.php:131-149`, `app/Services/WompiService.php:1079-1082`, `routes/console.php:11-21`.

**Evidencia:** el stock se descuenta al crear el pedido, también en contraentrega. El único cierre automático filtra `payment_method = wompi`. No existe comando ni política para pedidos contraentrega en `pendiente_de_pago`.

**Impacto:** un pedido abandonado (o creado por un bot) bloquea inventario hasta que un admin lo cancele a mano. Repetido, agota stock sin una sola venta.

**Fix propuesto:** TTL para contraentrega pendiente (por ejemplo 24-48 h) con cancelación y restock, o reservar stock solo al confirmar el abono.

### P2-05 · Sin idempotencia ni bloqueo de doble envío en checkout

**Archivos:** `app/Livewire/Checkout/CheckoutForm.php:103-142`, `resources/views/livewire/checkout/checkout-form.blade.php:369`, `app/Services/CheckoutService.php:96-164`.

**Evidencia:** no hay token de idempotencia ni guard de "procesando"; el botón no usa `wire:loading.attr="disabled"`. El carrito se limpia dentro de la misma transacción, al final (`:152`), y la sesión usa driver `database` sin lock.

**Impacto:** dos peticiones concurrentes pueden leer el mismo carrito antes de que la primera confirme, crear dos pedidos y descontar stock dos veces si hay existencias. Un doble clic secuencial sí cae en "carrito vacío"; el riesgo real es la concurrencia.

**Estado de verificación:** verificado por lectura; reproducción con peticiones paralelas pendiente (requiere PostgreSQL).

**Fix propuesto:** clave de idempotencia por intento de checkout + deshabilitar el envío en cliente + lock de sesión o lock por carrito.

### P2-06 · Registro público sin rate limit: bombardeo de correos

**Archivos:** `routes/web.php:63-67`, `app/Http/Controllers/Auth/RegistrationController.php:37-77`.

**Evidencia:** `POST /register` no tiene `throttle`; cada llamada hace `updateOrCreate` de la verificación y `Mail::to(...)->send(...)`. El reenvío sí respeta `last_sent_at`, pero el alta inicial no.

**Impacto:** cualquiera puede enviar correos ilimitados a direcciones arbitrarias (cuota y costo de Resend), y sobrescribir la verificación pendiente de un correo ajeno, dejando al titular sin poder completar su registro.

**Fix propuesto:** throttle por IP y por correo (por ejemplo 5/hora), más honeypot o captcha. Test: la sexta solicitud recibe 429.

### P2-07 · Dependencias con avisos de seguridad

**Evidencia:** `composer audit` y `npm audit` al 2026-11-25:

| Paquete | Versión | Aviso | Explotable hoy |
|---|---|---|---|
| `livewire/livewire` | 4.4.6 | Medium: bypass de `#[Authorize]` (fix 4.4.8) | No: la app no usa `#[Authorize]` |
| `laravel/framework` | 13.33.0 | Low: Task Output Injection en procesos concurrentes (fix 13.40) | Improbable en este uso |
| `symfony/http-foundation` | 8.1.7 | Varios: host elegido por el cliente, bypass de path, HEAD (fix 8.1.11) | Depende de proxy/config |
| `symfony/http-kernel`, `mime`, `routing` | 8.1.7 / 8.1.6 | Fixes de seguridad pendientes | Depende |
| `vite` | 8.3.1 | Moderate: `escapeCmdArgs()` en Windows (fix 8.3.3) | No en Linux/Railway |

**Fix propuesto:** `composer update livewire/livewire laravel/framework symfony/*` y `npm update vite`, con suite completa y CI.

### P2-08 · Sin cabeceras de seguridad

**Evidencia:** búsqueda de `Content-Security-Policy`, `X-Frame-Options`/`frame-ancestors`, `HSTS` y `Referrer-Policy` en `app/`, `bootstrap/`, `config/` y `public/`: 0 resultados.

**Impacto:** el panel admin y el checkout son embebibles en un iframe ajeno (clickjacking); ante un XSS no hay CSP que limite la ejecución; sin HSTS el primer acceso puede ir por HTTP.

**Fix propuesto:** middleware de cabeceras (`frame-ancestors 'none'`, `Referrer-Policy`, `X-Content-Type-Options`) y HSTS en el proxy/host.

### P2-09 · Transición de estado sin lock puede revivir un pedido cancelado

**Archivos:** `app/Services/OrderStatusService.php:109-138`, `app/Http/Controllers/Admin/OrderController.php:110-129`.

**Evidencia:** `transition()` lee el estado del modelo en memoria, valida y hace `$order->save()` sin transacción ni `lockForUpdate`, ni actualización condicional (`where status = from`). La cancelación y el webhook sí bloquean la fila.

**Impacto:** si una cancelación concurrente gana la carrera, la transición puede guardar `pagado` sobre un pedido ya `cancelado`, reviviéndolo con el stock ya restaurado. Ventana estrecha, consecuencia grave.

**Fix propuesto:** bloqueo de fila + revalidación dentro de transacción, o `UPDATE ... WHERE status = ?` y comprobar filas afectadas.

### P3-10 · `trustProxies('*')` y `redirectUrl` construido desde el request

**Archivos:** `bootstrap/app.php:19`, `app/Services/WompiService.php:204-223`.

**Evidencia:** se confía en cualquier proxy. `httpsBase()` usa `config('app.url')` solo si ya es https; si no, toma el host del request.

**Impacto:** con `APP_URL` mal configurada (http), un atacante podría influir en el host de retorno de Wompi. En producción con `APP_URL` https el riesgo se anula. Verificar la variable en Railway.

### P3-11 · Referencia desconocida en `transaction.updated` responde 404

**Archivo:** `app/Http/Controllers/WompiWebhookController.php:76-80`.

**Evidencia:** pedido no encontrado → 404. En reembolsos el mismo caso responde 200 para evitar reintentos (`:122-131`).

**Impacto:** Wompi reintenta eventos de referencias que no existen en este sistema; ruido y posibles ráfagas.

### P3-12 · `AGENTS.md` declara Laravel 11; el proyecto usa Laravel 13.33

**Evidencia:** `AGENTS.md` §2 frente a `composer.lock` (`laravel/framework v13.33.0`, `livewire/livewire v4.4.6`, Symfony 8.1, PHP 8.4).

**Impacto:** un agente o desarrollador nuevo asume APIs y comportamientos de Laravel 11.

### P3-13 · `admin/products` y `admin/productos` duplican el mismo resource

**Archivo:** `routes/web.php:118,159-161`.

**Impacto:** dos nombres para la misma acción; divergencia futura y ruido en `route:list`.

### P3-14 · Enumeración de correos en registro

**Archivo:** `app/Http/Requests/RegisterRequest.php:24,44`.

**Evidencia:** `Rule::unique('users','email')` con mensaje "Ese correo ya está registrado".

**Impacto:** permite confirmar si un correo tiene cuenta. Aceptado por usabilidad; se documenta como riesgo consciente.

### P3-15 · Throttle de login por email+IP, no por IP

**Archivo:** `app/Livewire/Auth/Login.php:85-88`.

**Impacto:** un atacante puede rotar correos y multiplicar intentos desde la misma IP. Con contraseñas robustas el riesgo es bajo.

### P3-16 · Sin whitelist de `event` en el webhook

**Archivo:** `app/Http/Controllers/WompiWebhookController.php:56-60`.

**Evidencia:** todo evento firmado que no sea reembolso se procesa como `transaction.updated`.

**Impacto:** un evento firmado de otro tipo con `data.transaction.status = APPROVED` aprobaría el pedido. Requiere que Wompi firme ese evento; defensa en profundidad.

### P3-17 · `fee_in_cents = 0` en el payload V2 de reembolso

**Archivo:** `app/Services/WompiService.php:837-854`.

**Evidencia:** el comentario reconoce que producción podría exigir la comisión real.

**Impacto:** si producción la exige, los reembolsos fallarían con 4xx; no verificable sin credenciales de producción.

---

## Zonas revisadas sin hallazgo (pasada 1)

- Firma de eventos Wompi con `hash_equals` y concatenación por `signature.properties` (`WompiService:355-388`).
- Validación de monto y moneda antes de mover estado, en transacción y reembolso (`:451-475`, `:614-625`).
- Bloqueo de la fila del pedido en webhook, cancelación y reembolso (`:501-527`, `:650-718`, `:989-1023`).
- Stock con `lockForUpdate` en creación, cancelación y restock (`CheckoutService:110-127`, `WompiService:1029-1038`, `OrderCancellationService:354-363`).
- Idempotencia de reembolsos por máquina de estados y `refund_status`.
- Código de pedido aleatorio con verificación de unicidad (`CheckoutService:175-186`).
- Token público HMAC del pedido y comparación en tiempo constante (`OrderLink:33-41`, `PublicOrderController:21-27`).
- Historial del cliente acotado a `auth()->user()->orders()` (`Customer/OrderController:31-55`).
- Reembolso y confirmación de abono exclusivos de admin en rutas (`routes/web.php:130-133`) — salvo el bypass P1-01.
- Dinero en enteros COP; snapshot de precio en `order_items`.
- Carrito se limpia solo después de confirmar el pedido (`CheckoutService:151-152`).
- Consentimiento dentro de la misma transacción (`CheckoutService:154-161`).

---

## Pasada 2 — Autenticación y autorización

Alcance: registro, verificación por código, login, logout, recuperación de contraseña, cambio de contraseña del cliente, cambio de datos, sesión, cookies, rutas `_dusk`, webhook de Resend y la matriz completa de 94 rutas.

### P0-18 (condicional) · Rutas `_dusk/login/{id}` activas si `APP_ENV` no es `production`

**Archivos:** `vendor/laravel/dusk/src/DuskServiceProvider.php:20-33`, `config/app.php`, `railway.json`.

**Evidencia:** Dusk registra `GET /_dusk/login/{userId}/{guard?}` cuando `! app()->environment('production')`. Esa ruta autentica como el usuario indicado por ID, sin credenciales. `APP_ENV` no está versionado (`.env` está en `.gitignore` y nunca estuvo en el historial). El valor por defecto de Laravel es `production`, así que la postura segura es la que aplica si nadie define la variable.

**Impacto:** si en Railway alguien define `APP_ENV=local` o `staging`, `GET /_dusk/login/1` inicia sesión como el usuario 1 —normalmente el admin— sin contraseña. Es bypass total de autenticación.

**Verificación:** `php artisan about --only=environment` en Railway, y `curl -o /dev/null -s -w '%{http_code}' https://<host>/_dusk/user`. Debe responder 404.

**Fix:** confirmar `APP_ENV=production`; instalar dependencias con `--no-dev` en el build; test que afirme 404 en producción.

### P2-19 · El enlace de recuperación se construye con el Host del request

**Archivos:** `app/Notifications/ResetPasswordNotification.php:26`, `bootstrap/app.php:17`, `composer.lock` (`symfony/http-foundation 8.1.7`).

**Evidencia:** `ResetPasswordNotification` usa `resetUrl()` de Laravel, que hace `url(route('password.reset', [...], absolute: false))`. `url()` toma esquema y host del request actual. No existe `TrustHosts`, ni `URL::forceRootUrl`, ni `URL::forceScheme` en `app/`, `bootstrap/` ni `config/`. Además `trustProxies(at: '*')` confía en cualquier proxy. El aviso de `composer audit` para `symfony/http-foundation` (CVE-2026-135802, "Generated URLs Can Point to a Host Chosen by the Client") describe exactamente este escenario; la versión instalada (8.1.7) está afectada y la corrección llega en 8.1.11.

**Impacto:** el atacante solicita el restablecimiento para la víctima con un host controlado. El correo sale con `http://evil.tld/restablecer-contrasena/<token>?email=...`; cuando la víctima hace clic, el token queda registrado en el servidor del atacante y la cuenta se toma.

**Reproducido:** `POST /recuperar-contrasena` con `X-Forwarded-Host: evil.example` generó `http://evil.example/restablecer-contrasena/00a568ad…?email=victima%40tagq.test`. No hace falta forjar el `Host`: `trustProxies('*')` fija los proxies confiados en `0.0.0.0/0` y `::/0`, así que el header se acepta desde cualquier cliente. En Railway queda por confirmar si el borde sobrescribe `X-Forwarded-Host`; comprobación segura: `curl -s -H 'X-Forwarded-Host: evil.example' https://<host>/ | grep -c evil.example`.

**Fix:** actualizar `symfony/http-foundation` y `symfony/http-kernel` a ≥ 8.1.11; añadir `TrustHosts` con el dominio real o `URL::forceRootUrl(config('app.url'))` en `AppServiceProvider`.

### P2-20 · Cambio de correo sin verificación ni contraseña actual

**Archivos:** `app/Http/Controllers/Customer/AccountController.php:28-35`, `app/Http/Requests/UpdateAccountRequest.php:15-27`, `routes/web.php` (`PUT /mi-cuenta/datos`).

**Evidencia:** `update()` aplica `$request->validated()` con solo `name` y `email`. No pide contraseña actual, no envía código al correo nuevo, no avisa al correo anterior y no marca `email_verified_at = null`.

**Impacto:** con una sesión robada (XSS, equipo compartido, cookie sin `Secure`) el atacante mueve la cuenta a su propio correo y usa "olvidé mi contraseña" para fijar una nueva: toma permanente. El cambio de contraseña sí exige contraseña actual + código al correo; el de correo no, y lo anula por completo.

**Reproducido:** `PUT /mi-cuenta/datos` con un correo nuevo y sin contraseña cambió `email` de `viejo@tagq.test` a `atacante@evil.test`.

**Fix:** exigir contraseña actual y código enviado al correo nuevo antes de aplicar el cambio; notificar al correo anterior; invalidar la verificación hasta confirmar.

### P2-21 · El throttle de login se salta rotando `X-Forwarded-For`

**Archivos:** `bootstrap/app.php:17`, `app/Livewire/Auth/Login.php:85-88`.

**Evidencia:** `throttleKey()` es `mb_strtolower($email).'|'.request()->ip()`. Con `trustProxies(at: '*')`, `request()->ip()` se resuelve desde el `X-Forwarded-For` que envía el cliente.

**Impacto:** cambiar el header en cada intento produce una clave distinta; el límite de 5 intentos por minuto desaparece y la fuerza bruta contra una cuenta queda sin freno. También permite falsificar la IP en logs y en cualquier control futuro basado en IP. Con contraseñas robustas el riesgo baja, pero el control deja de existir.

**Reproducido:** con los proxies confiados del proyecto (`0.0.0.0/0`, `::/0`), una petición con `REMOTE_ADDR=10.0.0.9` y `X-Forwarded-For=203.0.113.7` devuelve `request()->ip() = 203.0.113.7`.

**Fix:** confiar solo en los rangos del proxy de Railway (o en ninguno si el borde reescribe la IP); añadir un límite global por IP; test: 6 intentos con `X-Forwarded-For` rotado siguen bloqueados.

### P2-22 · Reemplazo de una verificación expirada: cuenta creada con contraseña ajena

**Archivos:** `app/Http/Requests/RegisterRequest.php:26-27`, `app/Http/Controllers/Auth/RegistrationController.php:41-73`.

**Evidencia:** la regla `Rule::unique('registration_verifications','email')->where('expires_at','>', now())` solo bloquea filas **vigentes**. Pasados los 10 minutos, un tercero puede enviar `POST /register` con el correo de la víctima; `updateOrCreate(['email' => ...])` reemplaza `name`, `password` (hash) y `code`, y el correo con el nuevo código llega a la bandeja de la víctima.

**Impacto:** si la víctima dejó la pestaña de verificación abierta y pide reenvío después de la expiración, el código que recibe pertenece a la fila del atacante y la cuenta se crea con la contraseña que el atacante eligió. Precondición: conocer el correo y coincidir en esa ventana; impacto: toma de cuenta.

**Fix:** no persistir la contraseña en la fila de verificación (guardarla en sesión firmada o pedirla de nuevo al verificar); ligar el código a un token aleatorio, no solo al correo.

### P3-23 · `/resend/webhook` sin secreto

**Archivos:** `vendor/resend/resend-laravel/src/Http/Controllers/WebhookController.php:35-40`, `.env.example`.

**Evidencia:** el middleware de firma solo se registra si `config('resend.webhook.secret')` tiene valor. Ni `.env` ni `.env.example` definen `RESEND_WEBHOOK_SECRET`, y no hay listeners de esos eventos en `app/`.

**Impacto:** endpoint público que acepta JSON arbitrario y despacha eventos. Hoy sin consumidores: ruido y superficie. Si mañana se añade un listener de `email.bounced` o `email.complained`, cualquiera podría dispararlo.

**Fix:** definir el secreto en producción o no exponer la ruta.

### P3-24 · Correos con distinta capitalización crean cuentas distintas

**Evidencia:** `users.email` es `varchar unique` en PostgreSQL (sensible a mayúsculas). Registro, login y recuperación no normalizan; solo el throttle usa `mb_strtolower`.

**Impacto:** `Foo@x.com` y `foo@x.com` son cuentas distintas. Un usuario puede quedar sin acceso si escribe otra capitalización, y el correo de recuperación puede ir a la cuenta equivocada.

**Fix:** normalizar a minúsculas al registrar y autenticar; índice único sobre `lower(email)`.

### P3-25 · Política de contraseñas débil

**Evidencia:** `min:8` y `confirmed`, sin `max`, sin complejidad, sin `Password::uncompromised()`, en registro, reset, panel y cambio propio.

**Impacto:** contraseñas triviales de 8 caracteres pasan; bcrypt trunca a 72 bytes sin que nadie lo sepa.

**Fix:** `Password::defaults()` con `min(12)`, `max(72)` y verificación contra filtraciones.

### P3-26 · Cookies de sesión sin configuración de producción documentada

**Archivos:** `config/session.php:50,172,185,202`, `.env.example`.

**Evidencia:** `SESSION_SECURE_COOKIE` y `SESSION_ENCRYPT` se leen del entorno y no aparecen en `.env.example`; quedan en `null` y `false`.

**Impacto:** si Railway no define `SESSION_SECURE_COOKIE=true`, la cookie viaja sin `Secure`; con `SESSION_ENCRYPT=false`, el payload de sesión se guarda en claro en PostgreSQL.

**Fix:** documentarlas en `.env.example` y fijarlas en producción.

### P3-27 · Acciones sensibles sin re-autenticación

**Evidencia:** reembolso, cambio de rol, desactivación de usuarios y cambio de correo no piden la contraseña de nuevo (`password.confirm`).

**Impacto:** una sesión secuestrada conserva capacidad destructiva sin barrera adicional.

**Fix:** `->middleware('password.confirm')` en el grupo admin sensible y en el cambio de correo.

---

## Zonas revisadas sin hallazgo (pasada 2)

- Login: `is_active` dentro de `Auth::attempt`, 5 intentos/60 s, mensaje genérico, `session()->regenerate()`, contador limpio al acertar.
- Logout: `POST` + `auth`, `invalidate()` + `regenerateToken()`.
- Recuperación: respuesta uniforme (no enumera cuentas), broker con 60 min, `throttle:6,1`, `remember_token` rotado, error genérico.
- Cambio de contraseña del cliente: `current_password`, código al correo, TTL 10 min, 5 intentos, throttles con prefijo propio, sesión invalidada, `code` y `password` en `$hidden`.
- Registro: código de 6 dígitos con `random_int`, hash bcrypt de código y contraseña, TTL 10 min, 5 intentos, sin auto-login.
- `EnsureUserIsActive` en el grupo `web`: cierra sesión y responde 401 a JSON.
- `mis-pedidos` acotado a `auth()->user()->orders()`.
- Enlace público de pedido con HMAC y comparación en tiempo constante.
- `storage/{path}` (GET y PUT) exige URL firmada; el disco `local` es privado y el `PUT` requiere `upload=true` + firma relativa.
- No se usa `#[Authorize]` ni `#[Json]` de Livewire: el aviso de Livewire 4.4.6 no aplica.
- 94 rutas clasificadas en `matriz-rutas.md`: 27 solo admin, 17 admin/empleado, 13 autenticadas, 7 solo cliente, 13 públicas, 2 webhooks, 15 de framework/health.

---

## Pasada 3 — Entrada y salida

Revisado: XSS (Blade y DOM), SQL crudo, mass assignment, uploads, redirecciones, cookies, CSRF y cantidades del carrito. **Sin hallazgos nuevos.**

### Zonas revisadas sin hallazgo (pasada 3)

- **XSS en Blade:** el único `{!! !!}` es `components/analytics/event.blade.php:22`, un `<script type="application/json">` con `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`, que impide cerrar la etiqueta. El resto usa `{{ }}`. `@js`/`Js::from` escapan en los cinco puntos donde se usan.
- **XSS en DOM:** `resources/js` no usa `innerHTML`, `insertAdjacentHTML`, `document.write`, `eval` ni `new Function`; no hay `x-html`. Las cookies de analítica se escriben con `document.cookie` sin datos de terceros.
- **SQL:** ningún `whereRaw`/`selectRaw`/`orderByRaw` interpola entrada; los fragmentos son literales estáticos (`CASE WHEN role = 'admin'`, `count(*)`). Filtros de catálogo pasan por bindings y listas blancas (`CatalogQuery`, `CatalogFilterRequest`).
- **Mass assignment:** `$request->all()` aparece solo en `WompiWebhookController:50`, donde se lee el payload tras validar la firma; no se pasa a `create()`/`update()`/`fill()`. Todos los demás usan `validated()`.
- **Uploads:** `imagenes` limitado a 5, cada archivo `image` + `mimes:jpg,jpeg,png,webp` + `max:5120`; `imagenes_existentes` se cruza con `array_intersect` contra las del producto, así que no se puede borrar ni inyectar URLs ajenas. Los borrados van por `deleteByUrls` con las URLs ya asociadas.
- **Redirecciones:** no hay `redirect()->to/away` con entrada del usuario; no hay open redirect.
- **Cookies:** solo se excluyen de cifrado `tagq_analytics_consent` y `tagq_purchase_tracked` (consentimiento y códigos de pedido ya medidos). No llevan sesión, token ni credenciales.
- **CSRF:** la única excepción es `webhooks/wompi`, que valida firma HMAC. `/resend/webhook` ya está registrado en P3-23.
- **Carrito/checkout:** `clampQuantity` fuerza entero ≥ 1 y tope por stock; el checkout exige `acceptTerms` y `acceptPrivacy`; el correo del pedido se valida con `email`.
- **Sesión:** `session()->regenerate()` en login y `invalidate()` + `regenerateToken()` en logout (pasada 2); `EnsureUserIsActive` global en `web`.

---

## Pasada 4 — Panel de administración

Revisado: 8 controladores del panel, 45 rutas admin, permisos por rol, acciones destructivas, N+1 y validación. **Un hallazgo nuevo (P3-28)** y dos matices de acceso efectivo.

### P3-28 · El binding corre antes del rol: 403 vs 404 enumera recursos del panel

**Archivos:** `bootstrap/app.php`, `app/Http/Middleware/EnsureUserHasRole.php`.

**Evidencia:** con un cliente autenticado, `PATCH /admin/orders/2/status` (pedido existente) → **403**, `PATCH /admin/orders/999999/status` → **404**. Igual en `GET /admin/orders/{id}`, `PATCH /admin/users/{id}/toggle-active`, `PATCH /admin/clientes/{id}/toggle-active` y `GET /admin/products/{id}/edit`. El invitado recibe 302 en ambos casos porque `auth` sí corre antes del binding.

**Causa:** `SubstituteBindings` está en la lista de prioridad de Laravel antes que el middleware personalizado `EnsureUserHasRole`; el binding resuelve el modelo (404) antes de comprobar el rol (403).

**Impacto:** una cuenta de cliente puede distinguir IDs existentes de inexistentes en pedidos, usuarios, clientes y productos del panel. Divulgación menor de volumen y secuencia; no permite leer ni modificar.

**Fix:** registrar `EnsureUserHasRole` antes de `SubstituteBindings` en la prioridad de middleware (`$middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserHasRole::class)`), o mover la comprobación a una policy que corra antes del binding.

### Matices de acceso efectivo (no son hallazgos)

- `admin.products.store`, `admin.products.create`, `admin.products.destroy` y sus alias `admin.productos.*` declaran `role:admin,empleado`, pero el controlador o el FormRequest exigen admin: el empleado recibe **403**. El acceso efectivo es: admin para crear/eliminar; admin y empleado para listar, editar y actualizar.
- `admin.orders.cancel` es admin/empleado, pero para un Wompi pagado delega en el reembolso (base de P1-01); el reembolso directo `admin.orders.refund` sí es solo admin.

### Zonas revisadas sin hallazgo (pasada 4)

- `UserController`: el último admin activo no puede perder el rol ni desactivarse; nadie puede desactivar su propia cuenta; `ensureTeamMember` devuelve 404 para clientes.
- `CustomerController`: solo admin; `ensureCustomer` devuelve 404 para staff; la actualización se limita a nombre y correo.
- `UserPasswordController`: solo staff; un cliente siempre da 404; contraseña mínimo 8 con confirmación; la contraseña del cliente nunca se cambia desde el panel.
- `ProductController::destroy`: bloquea productos con `order_items` y borra las imágenes de Cloudinary solo después de esa comprobación.
- `BrandController::destroy`: bloquea marcas con productos. `CollectionController::destroy`: desvincula productos y nunca los borra.
- `confirmAdvance`: `UPDATE` condicional (`advance_confirmed_at IS NULL`, estado pendiente, contraentrega, envío > 0); dos confirmaciones simultáneas no sobrescriben la evidencia.
- **N+1:** productos con `category`/`brand`; pedidos con `user`/`items.product`; clientes con `withCount('orders')`; marcas y colecciones con `withCount('products')`; dashboard con `user`/`category`. Las vistas no cargan relaciones perezosas adicionales.
- Formularios admin: todos los FormRequest autorizan admin o admin+empleado según la operación; validación presente; `validated()` en todas las escrituras.

---

## Pasada 5 — Storefront y responsive

Revisado: home, catálogo, ficha de producto, carrito (vacío y con artículo), checkout (vacío y con artículo), páginas legales y los paneles interactivos (menú móvil, submenú Tienda, búsqueda, filtros de catálogo y drawer del carrito) a **360, 768 y 1280 px**. **Un hallazgo nuevo (P2-29)** y dos observaciones de pulido menores.

### P2-29 · La imagen de la categoría «Niños» en la home responde 404 en Cloudinary

**Archivo:** `resources/views/storefront/home.blade.php:227` (array `$categoryImages`, clave `ninos`).

**Evidencia:** la URL hardcodeada de Cloudinary devuelve **404**:

```
curl -o /dev/null -w "%{http_code}" <URL de la clave ninos>
→ 404
```

El navegador la reporta como imagen rota (`naturalWidth === 0`) en las tres anchuras. Las otras dos imágenes de categoría (`caballero`, `dama`) responden **200**. La captura `home-360-categorias.png` y `home-1280-categorias.png` muestran el marco vacío con el icono de imagen rota en la tarjeta «Niños»; el resto de la home no tiene imágenes rotas (40 imágenes en total, 0 sin `alt`).

**Causa:** el asset fue eliminado o el ID público de Cloudinary cambió; la URL quedó fijada en la vista y no se valida en ningún punto.

**Impacto:** la tarjeta de una de las tres categorías principales se ve rota en todos los dispositivos. El enlace sigue navegando al catálogo filtrado, pero la primera impresión de la home queda dañada. No afecta dinero ni datos.

**Fix:** sustituir la URL por un asset vigente. Para que no vuelva a pasar, mover las tres imágenes de categoría a un único punto configurable (config o `public/images/categories/`) y añadir un test que compruebe que cada ruta declarada existe/responde; si se mantiene Cloudinary, el test debe validar la lista de IDs contra un inventario versionado, no hacer HTTP a un tercero en la suite.

### Observaciones de pulido (no son hallazgos)

- **Placeholder del buscador a 360:** «Nombre, marca o descripción» se recorta a «Nombre, marca o desc» dentro del input del panel de búsqueda. El campo funciona y no desborda la página; es cosmético.
- **Atajos del menú móvil:** «Damas» y «Caballeros» tienen enlace directo en el panel móvil; «Niños» solo aparece dentro del submenú «Tienda». Es una decisión de diseño documentada en el propio layout, no un defecto funcional, pero conviene unificar el criterio.

### Zonas revisadas sin hallazgo (pasada 5)

- **Overflow horizontal:** 0 en las 54 combinaciones (6 páginas × 3 anchuras) y también con el menú móvil, el submenú Tienda, el panel de búsqueda, los filtros de catálogo y el drawer del carrito abiertos. `scrollWidth === clientWidth` en todos los casos.
- **Imágenes:** 40 en home, 33 en catálogo, 19 en ficha, 10 en carrito/checkout/legal; **0 sin `alt`** y una sola rota (P2-29). Las tarjetas de producto usan `alt` con el nombre y las de categoría con «Categoría …».
- **Jerarquía:** exactamente un `h1` por página en las 18 combinaciones (home, catálogo, producto, carrito, checkout y legal × 3 anchuras).
- **Home:** hero, productos recientes, categorías, «Los más vendidos» y cierre se apilan sin solaparse. El carrusel de favoritos desborda a propósito y se desliza; los precios caben dentro de cada tarjeta (medido: span de 81.9 px en slide de 101.3 px). El corte aparente en la captura es el borde del viewport, no un recorte del texto.
- **Catálogo:** la barra de orden, el botón «Filtros» y el panel desplegable funcionan a 360; el panel se abre inline y no tapa el grid; la paginación y el contador «Mostrando 1–12 de 12» se leen completos.
- **Ficha de producto:** galería, ficha y relacionados se apilan correctamente; el botón de compra y el selector de cantidad quedan alcanzables a 360.
- **Carrito y checkout:** estado vacío correcto; con artículo, el resumen y el formulario se apilan sin desbordar; las casillas de términos y privacidad están presentes y son visibles a 360/768/1280; el drawer del carrito a 1280 abre y cierra sin overflow.
- **Legal:** el aviso de borrador, la fecha, la versión y el cuerpo se leen a 360 sin desbordar; la URL del vendedor sale de `config('app.url')` (`App\Support\Legal::seller('website')`), no está hardcodeada.
- **Navegación:** menú móvil, submenú Tienda, panel de búsqueda y cierre por Escape/fondo revisados; los `aria-label`, `aria-expanded` y `aria-controls` están presentes en los disparadores.

---

## Pasada 6 — Legal y analítica

Revisado: `app/Support/Analytics.php`, `app/Support/Legal.php`, `app/Services/ConsentService.php`, `app/Services/CheckoutService.php`, `app/Http/Controllers/Auth/RegistrationController.php`, los tres componentes `components/analytics/*`, `resources/js/app.js` (módulo de analítica), `config/legal.php`, las siete vistas legales y los tests `ConsentTest`, `AnalyticsConsentTest` y `LegalPagesTest`. **Dos hallazgos nuevos (P3-30 y P3-31)** y cuatro observaciones.

### P3-30 · El evento de la página donde se acepta el consentimiento se pierde

**Archivos:** `resources/views/components/analytics/event.blade.php:21`, `resources/js/app.js:782-810` y `:888-916`.

**Evidencia dinámica** (Chrome headless, `GOOGLE_ANALYTICS_ID=G-AUDIT123`, cookies limpias):

| Momento | `[data-analytics-event]` en el DOM | `window.gtag` | `dataLayer` |
|---|---|---|---|
| Antes de aceptar | 0 | `undefined` | `null` |
| Tras pulsar «Aceptar» en la misma página | 0 | `function` | `js`, `config` — **sin `view_item`** |
| Segunda carga, ya con cookie | 1 (`view_item`) | `function` | evento emitido |

**Causa:** el servidor solo pinta el JSON del evento si `Analytics::enabled()` es true, y eso exige la cookie de consentimiento. `loadAnalytics()` llama a `flushAnalyticsEvents()` al aceptar, pero ese `flush` solo recorre nodos `[data-analytics-event]` que ya existan en el DOM; en la primera página no hay ninguno. El comentario de `app.js:807-808` («los eventos de esta misma página ya estaban declarados en el HTML») describe una situación que el `@if` de la vista impide.

**Impacto:** el `view_item` de la ficha donde el visitante acepta, el `begin_checkout` del checkout donde acepta y el `purchase` de la confirmación donde acepta no se emiten en esa carga. El embudo subestima la primera página aceptada; el `purchase` se recupera si el visitante recarga, los otros no. No afecta dinero ni datos personales.

**Fix:** declarar siempre el `<script type="application/json" data-analytics-event>` (es un JSON inerte, no envía nada a Google) y dejar que `flushAnalyticsEvents()` lo emita solo cuando `gtag` exista. Alternativa: tras aceptar, recargar los eventos de la página por Livewire/fetch. El test debe cubrir «aceptar en la ficha emite `view_item` sin recargar».

### P3-31 · El consentimiento de registro se guarda antes de verificar el correo y se liga a todos los registros de ese correo

**Archivos:** `app/Http/Controllers/Auth/RegistrationController.php:63-70` (registro en `store`) y `:142` (`linkToUser` en `verify`), `app/Services/ConsentService.php:82-89`.

**Evidencia de código:** `store()` crea los dos `ConsentRecord` con `email = $data['email']` y `user_id = null` **antes** de que el correo se verifique. `linkToUser()` asocia al usuario **todos** los registros con ese correo, `source = register` y `user_id = null`, sin distinguir cuál solicitud los generó. Un tercero puede enviar el formulario con el correo de otra persona y aceptar las casillas; esos registros quedan con la IP y el user agent del tercero y, cuando el titular real se registra y verifica, `linkToUser` los asocia también a su cuenta. El test `ConsentTest::test_el_registro_guarda_evidencia_y_la_asocia_al_usuario_verificado` cubre el camino feliz (mismo actor envía y verifica), no el de un tercero.

**Impacto:** la evidencia de consentimiento del titular puede contener aceptaciones que él no hizo, con fecha e IP ajenas. No crea cuentas ni otorga acceso (el tercero no puede verificar el código), pero contamina la prueba legal que la app dice conservar.

**Fix:** registrar la evidencia en `verify()` con los datos de la verificación pendiente, o guardar el `id` de los registros creados en la sesión y asociar solo esos en `linkToUser()`. El test debe cubrir «un tercero envía el formulario con el correo de la víctima; al verificar la víctima, su cuenta no queda ligada a los registros del tercero».

### Observaciones (no son hallazgos)

- **Cookie de consentimiento sin `Secure`:** `writeAnalyticsConsent()` y `markAnalyticsOnce()` escriben con `path=/; samesite=lax` y un año de vigencia, sin `Secure`. En producción HTTPS conviene añadirlo; el impacto es bajo porque la cookie solo guarda `accepted`/`rejected` y códigos de pedido ya medidos.
- **Dedupe de `purchase` por navegador:** `tagq_purchase_tracked` no tiene tope de códigos ni se puede validar en servidor; borrar la cookie y recargar la confirmación vuelve a emitir `purchase`. Es una limitación conocida del diseño (el invitado no tiene otra identidad), no un defecto de dinero.
- **`user_id` de GA:** la política de privacidad y la de cookies describen GA4 y las cookies `_ga`/`_ga_*`, pero no mencionan explícitamente que se envía el `user_id` interno. Conviene añadirlo al texto antes de `LEGAL_DRAFT=false`.
- **Dependencias operativas:** `APP_URL` alimenta la URL del vendedor en el texto legal (`Legal::seller('website')`) y `LEGAL_*` alimenta nombre, NIT, ciudad y correos. `Legal::isDraft()` ya bloquea la publicación si falta un dato obligatorio, así que un `LEGAL_DRAFT=false` prematuro no publica marcadores; aun así, ambos deben quedar configurados en Railway antes de publicar.

### Zonas revisadas sin hallazgo (pasada 6)

- **Consentimiento previo:** sin cookie `accepted`, el servidor no pinta el cargador de Google ni los eventos; `gtag` no existe y no hay petición a Google. Verificado en navegador: `banner: true`, `events: 0`, `gtag: undefined`, `dataLayer: null`.
- **Banner:** rechazar y aceptar tienen el mismo tamaño y jerarquía; el aviso enlaza a la política de cookies; la decisión se guarda un año y no se vuelve a preguntar. Tras aceptar, el script se inyecta sin recargar y el `user_id` interno viaja solo si hay sesión.
- **Eventos:** `view_item` en la ficha, `begin_checkout` en el checkout, `add_to_cart` desde Livewire y `purchase` en la confirmación. Los cuatro usan `Analytics::item()`/`orderParams()`; los precios son el precio final real (oferta incluida) y `purchase` usa el código `TAG-XXXX` como `transaction_id`.
- **Dedupe de compra:** `purchaseIsCountable()` excluye `pendiente_de_pago` de Wompi, `cancelado` y `reembolsado`; cuenta contraentrega firme. `purchaseWasTracked()` evita reemitir en la misma carga.
- **XSS en analítica:** el evento se serializa con `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT` y se lee con `JSON.parse`; no se interpola nada en JavaScript ejecutable. El ID de medición viene de config, no de entrada.
- **Consentimiento de compra:** `CheckoutService::createOrder()` exige las dos casillas dentro de la transacción y guarda la evidencia con `version`, `document_hash` (SHA-256 de versión + contenido de la vista), fecha, IP, user agent y vínculo con pedido/usuario/correo. Sin casillas no hay pedido, no hay stock descontado y no hay evidencia.
- **Registro:** `RegisterRequest` exige `accept_terms` y `accept_privacy` como `accepted`; sin ellas no se crea la verificación ni se envía correo.
- **Legal:** las siete páginas (términos, privacidad, cookies, devoluciones, envíos, pagos, contacto) existen, responden 200, declaran versión y fecha propias y comparten layout. `Legal::isDraft()` combina `LEGAL_DRAFT` con la ausencia de datos obligatorios del vendedor, así que el aviso de borrador no se apaga por accidente.
- **Privacidad:** la política declara la evidencia técnica (fecha, IP, user agent, versión y hash), la finalidad, los terceros (Wompi, Cloudinary, Resend, Google LLC), la transferencia internacional y los canales de PQRS.
- **Cookies:** el inventario de la política coincide con las cookies reales: sesión/CSRF, `tagq_analytics_consent`, `_ga`, `_ga_*` y `tagq_purchase_tracked`; no hay cookies de publicidad.
- **Enlace público del pedido:** `/pedido/{code}/{token}` exige un HMAC-SHA256 del código con `APP_KEY`, comparado en tiempo constante; conocer el código no basta para leer el pedido. Solo lectura.

---

## Pasada 7 — Infraestructura y CI

Revisado: `.github/workflows/ci.yml` (jobs `tests` y `dusk`), `railway.json`, `nixpacks.toml`, `composer.json`, `package.json`, `.env.example`, `config/app.php`, `config/logging.php`, `config/queue.php`, `config/cache.php`, `config/session.php`, las 24 migraciones y `ProductionSeeder`. **Tres hallazgos nuevos (P3-32, P3-33 y P3-34)** y seis observaciones.

### P3-32 · Producción sirve con `php artisan serve`: un solo proceso, sin concurrencia real

**Archivos:** `railway.json:8` y `nixpacks.toml` (`[start] cmd`).

**Evidencia:** el comando de arranque es `php artisan serve --host=0.0.0.0 --port=${PORT:-8080}`. El servidor embebido de PHP atiende una petición a la vez por proceso. En una tienda, el checkout, la ficha, el panel y los webhooks de Wompi comparten ese único proceso; una petición lenta (por ejemplo, una subida a Cloudinary o un correo a Resend) bloquea a las demás.

**Impacto:** latencia y timeouts bajo concurrencia; los webhooks de Wompi pueden reintentar si el proceso está ocupado. No es una vulnerabilidad, pero sí un límite de capacidad real para una tienda en producción.

**Fix:** servir con `php-fpm` detrás de Caddy/nginx (o el runtime PHP de Railway que lo soporte), o al menos definir `PHP_CLI_SERVER_WORKERS` si se mantiene el servidor embebido. Verificar con una prueba de carga básica antes de una campaña.

### P3-33 · Los logs van a `storage/logs/laravel.log` (disco efímero, sin rotación) salvo `LOG_STACK=stderr`

**Archivos:** `config/logging.php:21` y `:57`, `.env.example:21`.

**Evidencia:** `LOG_CHANNEL` cae en `stack` y `LOG_STACK` cae en `single`. En Railway el sistema de archivos del contenedor es efímero: los logs se pierden en cada reinicio y `laravel.log` crece sin rotación dentro del contenedor. No hay `LOG_STACK=stderr` documentado en `.env.example` ni en `railway.json`.

**Impacto:** ante un fallo en producción (pago, webhook, correo) no quedan logs consultables después del reinicio, y el archivo puede llenar el disco del contenedor. Dificulta diagnosticar sin acceso al contenedor vivo.

**Fix:** definir `LOG_STACK=stderr` en Railway (Railway captura stderr) o `daily` con `LOG_DAILY_DAYS`; documentarlo en `.env.example`.

### P3-34 · `ProductionSeeder` pisa contraseña, nombre y rol del admin en cada deploy

**Archivo:** `database/seeders/ProductionSeeder.php:37-45`, ejecutado en cada arranque por `railway.json`/`nixpacks.toml`.

**Evidencia:** `User::updateOrCreate(['email' => $email], ['name' => ..., 'password' => $password, 'role' => 'admin'])`. El cast `hashed` cifra el valor, pero `updateOrCreate` **actualiza** el registro existente. Si el admin cambió su contraseña o su nombre desde la app, el siguiente deploy los revierte a `ADMIN_PASSWORD`/`ADMIN_NAME`. Si fue degradado a empleado, vuelve a admin.

**Impacto:** la rotación de contraseña del admin no persiste mientras `ADMIN_PASSWORD` esté definida; un cambio de nombre o de rol se pierde en el siguiente deploy. No otorga acceso a un tercero, pero rompe la expectativa de que los cambios desde la app son permanentes.

**Fix:** crear el admin solo si no existe (`firstOrCreate`) y dejar la actualización de contraseña/rol como una acción explícita (`admin:password` o similar); o documentar que `ADMIN_PASSWORD` es la fuente de verdad y que cambiarla en la app no sirve. Añadir un test que ejecute el seeder dos veces y compruebe que no sobrescribe una contraseña cambiada.

### Observaciones (no son hallazgos)

- **`RESEND_API_KEY` no está en `.env.example`:** `config/services.php:22` y el mailer `resend` la usan, pero la plantilla no la documenta. Un despliegue nuevo no sabe que debe definirla. Añadirla (y `RESEND_WEBHOOK_SECRET` si se implementa P3-23).
- **Duplicación del arranque:** `railway.json` (`startCommand`) y `nixpacks.toml` (`[start] cmd`) declaran el mismo comando; `railway.json` también declara `buildCommand: npm run build` y `nixpacks.toml` lo repite en `[phases.build]`. No rompe, pero dos fuentes de verdad se desincronizan.
- **CI sin auditoría de dependencias:** no hay `composer audit` ni `npm audit` en el pipeline; los avisos de P2-07 solo se ven a mano. Añadir un job advisory (o bloqueante para severidad alta).
- **CI sin `timeout-minutes` en `tests`:** solo `dusk` lo tiene (20 min). Un test colgado puede consumir el límite por defecto de GitHub (6 h).
- **`pint --test` es advisory:** el estilo no bloquea el merge. Es una decisión documentada; si se quiere consistencia, volverlo bloqueante cuando el repo esté normalizado.
- **`route:cache`/`view:cache` no se ejecutan:** el arranque solo hace `config:cache`. No es un defecto, pero cachear rutas y vistas reduciría el tiempo de arranque de cada petición.
- **`APP_ENV`/`APP_DEBUG`/`APP_URL` dependen de Railway:** los defaults del código son seguros (`production`, `false`, `http://localhost`), pero `APP_URL` mal configurada afecta correos, enlaces de pedido y la URL legal. Queda en la lista de verificación en producción (junto con P0-18).

### Zonas revisadas sin hallazgo (pasada 7)

- **`config:cache`:** no hay `env()` fuera de `config/` ni closures en `config/`; el cacheo no falla por esas causas.
- **Migraciones:** 24 archivos con `up()`/`down()`; las tablas `cache`, `cache_locks`, `jobs`, `failed_jobs` y `sessions` existen y cubren `CACHE_STORE=database`, `QUEUE_CONNECTION=database` y `SESSION_DRIVER=database`. La suite y Dusk corren contra PostgreSQL.
- **Colas:** no hay `ShouldQueue` en `app/Mail` ni jobs; los correos salen en la petición y `QUEUE_CONNECTION=database` no deja trabajo pendiente sin worker.
- **CI `tests`:** PostgreSQL 15 como servicio, PHP 8.4 con `pdo_pgsql`, `npm ci` + `npm run build`, `APP_KEY` desechable, `TEST_FAILURE_THRESHOLD` por defecto 0, grupo `critical` (dinero/stock) sin tolerancia, `concurrency` con cancelación y `permissions: contents: read`.
- **CI `dusk`:** depende de `tests`, usa `SESSION_DRIVER=database`, migra antes de arrancar, construye assets (sin `public/hot`), instala ChromeDriver con `--detect`, levanta el servidor con reintentos y corre `php artisan dusk`.
- **`public/hot` y `public/storage`:** gitignoreados; el CI construye el manifest real.
- **`ProductionSeeder`:** crea las tres categorías base con `firstOrCreate` y no duplica; solo crea el admin si `ADMIN_EMAIL`/`ADMIN_PASSWORD` están definidos.
- **Healthcheck:** `/up` está registrado en `bootstrap/app.php` y Railway lo usa con 100 s de timeout.
- **Nixpacks:** no declara el paquete `php` genérico (evita PHP 8.3), usa `NIXPACKS_PHP_ROOT_DIR=/app/public` y `npm run build` en la fase de build.

---

## Verificación dinámica ejecutada

PostgreSQL levantado el 2026-11-25. Suite base: `php artisan test` → **778 pruebas, 6.248 aserciones, 0 fallos** (26 s). Después de las pruebas de reproducción se volvió a correr: 778/778 en verde.

Seis hallazgos se reprodujeron con pruebas temporales PHPUnit (archivo eliminado después; cada corrección debe traer su test permanente); P3-30 se reprodujo además en navegador headless:

| Hallazgo | Prueba | Evidencia observada |
|---|---|---|
| P1-01 | Empleado autenticado cancela un Wompi pagado | `POST https://sandbox.wompi.co/v1/refunds` |
| P1-02 | Empleado marca `pagado` un Wompi pendiente | estado final `pagado` |
| P1-03 | El TTL cierra el pedido y luego llega `APPROVED` | `cancelado`, `refund_status = NULL`, `tx_late_1` guardado |
| P2-19 | `POST /recuperar-contrasena` con `X-Forwarded-Host: evil.example` | URL `http://evil.example/restablecer-contrasena/…` |
| P2-20 | Cliente cambia el correo sin contraseña | `viejo@tagq.test` → `atacante@evil.test` |
| P2-21 | Petición con `X-Forwarded-For` | `request()->ip() = 203.0.113.7` |
| P3-30 | Aceptar el banner en la ficha y leer `dataLayer` | `js` + `config`, sin `view_item`; segunda carga sí lo declara |

Pendiente de verificación dinámica:

- P0-18: requiere consultar `APP_ENV` en Railway; no se reproduce en local sin cambiar el entorno.
- P2-22: carrera de verificación de registro; reproducible con dos procesos y una fila expirada.
- P2-04, P2-05, P2-09: concurrencia y TTL; requieren pruebas de procesos paralelos.
- Capturas 360/768/1280: **pasada 5 completada** (54 combinaciones medidas; P2-29). Dusk: lo ejecuta CI en cada push/PR a `main`; en local depende de `APP_ENV`.

### Pasada 4 — matriz real por rol

Prueba temporal (`AuditRouteMatrixTest`, eliminada después) con PostgreSQL y `RefreshDatabase`: **78 rutas de aplicación × 4 actores** (invitado, cliente, empleado, admin) = 312 peticiones. La tabla completa con el código observado por rol está en `matriz-rutas.md`.

- Todas las rutas públicas respondieron **200** a los cuatro actores; los webhooks respondieron **401** (Wompi, firma inválida) y **400** (Resend, payload vacío); `storage/{path}` sin firma respondió **403**; `/up` respondió **200**.
- Rutas de invitado: 200 para invitado y 302 para autenticados (redirección de `guest`). Rutas autenticadas: 302 al login para invitado y 200 para los tres roles. Rutas admin/empleado: 302/403 para invitado/cliente y 200 para empleado/admin. Rutas solo admin: 302/403/403 y 200/302 para admin.
- `mis-pedidos/{order}`: 200 solo para el dueño; 404 para los demás roles autenticados (consulta acotada a `auth()->user()->orders()`, sin 403).
- Acciones destructivas y de dinero se probaron con IDs inexistentes para no ejecutar efectos: el rol autorizado recibió **404** tras pasar el middleware; el no autorizado, 302/403.
- **P3-28 confirmado:** con un cliente autenticado, un recurso existente da 403 y uno inexistente da 404 en las rutas del panel (pedidos, usuarios, clientes, productos).
- **P0-18 confirmado en `APP_ENV=testing`:** `GET /_dusk/login/{id}` respondió 200 y `GET /_dusk/user` devolvió `{"id":…,"className":"App\\Models\\User"}` con el admin. En producción no debe existir; queda pendiente verificar `APP_ENV` en Railway.

## Próximas pasadas

- ~~3. Entrada y salida (validación, XSS, uploads, CSRF, cookies).~~ **Completada: sin hallazgos nuevos.**
- ~~4. Admin (CRUDs, permisos, acciones destructivas, N+1).~~ **Completada: P3-28 y dos matices de acceso.**
- ~~5. Storefront y responsive (capturas 360/768/1280).~~ **Completada: P2-29 y dos observaciones de pulido.**
- ~~6. Legal y analytics (consentimiento, GA4, datos personales).~~ **Completada: P3-30, P3-31 y cuatro observaciones.**
- ~~7. Infra y CI (env, `config:cache`, migraciones, Railway, pipeline).~~ **Completada: P3-32, P3-33, P3-34 y seis observaciones.**

**Auditoría de lectura completa.** Queda la fase de corrección: cada hallazgo se arregla con su test (primero en rojo, luego en verde), se corre la suite completa y solo entonces se marca `[x]`. El orden recomendado es P1-01, P1-02, P1-03, P2-04, P2-05, P2-06, P2-07, P2-08, P2-09, P2-20, P2-21, P2-22, P2-29, P3-10 a P3-17, P3-23 a P3-28, P3-30 a P3-34. P0-18 y las variables operativas (`APP_ENV`, `APP_URL`, `GOOGLE_ANALYTICS_ID`, `LEGAL_*`) se verifican primero en Railway, porque no se reproducen en local.

La matriz de 94 rutas con su clase de acceso está en `matriz-rutas.md`; la columna «Verificado» ya tiene el resultado real por rol de la pasada 4.
