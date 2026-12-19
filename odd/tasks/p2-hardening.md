# Auditoría P2 — bloque restante

**Objetivo:** cerrar P2-04, P2-05, P2-06, P2-07, P2-09, P2-19 y P2-29 de `odd/audits/2026-11-25/auditoria.md`.
**Rama:** `fix/p2-hardening`, desde `origin/main` (`f6d7f3c`). Entrega en PRs encadenados por hallazgo (preferencia del dueño en el bloque P1).
**Entrega:** commits por unidad, test RED→GREEN, suite completa en verde antes de cada commit, verificación independiente en dinero/concurrencia/seguridad, CI antes de marcar `[x]`.
**Runner:** `php artisan test` contra PostgreSQL (`tagq_testing`). Base: 778/778.

## Specs

**S1 (P2-04) — Contraentrega abandonada.** Decisión del dueño (2026-12-15): TTL 48 h con cancelación y restock. Cancelar automáticamente pedidos `payment_method = contraentrega`, `status = pendiente_de_pago`, con abono de envío pendiente (`shipping_cost > 0`), `created_at <= now() - 48 h` y `advance_confirmed_at IS NULL`; restaurar stock una sola vez con el servicio de cancelación; no tocar Wompi, pedidos con abono confirmado, pedidos con envío gratis (no tienen abono que confirmar), estados posteriores ni pedidos recientes. Comando programado e idempotente, sin llamadas HTTP. Test: pedido de 49 h sin abono → cancelado + stock restaurado; con abono confirmado → intacto; de 47 h → intacto; Wompi → intacto; envío gratis → intacto; repetir el comando no duplica stock.

**S2 (P2-05) — Checkout idempotente.** Un intento de checkout no puede crear dos pedidos ni descontar stock dos veces. Token UUID de intento en sesión, guardado en `orders.checkout_token` con índice único; dos confirmaciones del mismo token devuelven el pedido existente sin volver a descontar stock ni reenviar el correo, y la violación del índice se resuelve devolviendo el pedido ganador. El token rota tras el éxito; el replay secuencial sobre el carrito vacío se rechaza. Botón deshabilitado con `wire:loading.attr="disabled"` y `wire:target="confirm"`. Test: dos confirmaciones del mismo token crean un solo pedido y descuentan stock una vez; el índice único rechaza tokens duplicados; tokens distintos crean pedidos distintos; token inválido se rechaza sin crear nada; el componente guarda y rota el token; doble clic secuencial no duplica; el marcado incluye el atributo; la suite existente de checkout sigue verde.

**S3 (P2-06) — Registro con rate limit y honeypot.** `POST /register` limitado a 5 solicitudes/hora por IP y 5/hora por correo; la sexta recibe 429. Campo honeypot oculto: si viene lleno, no se crea verificación ni se envía correo (respuesta genérica de éxito). Test: sexta por IP → 429; mismo correo desde otra IP → 429; honeypot → sin verificación ni mail; flujo legítimo intacto.

**S4 (P2-07) — Dependencias con avisos.** Actualizar las dependencias afectadas a versiones corregidas dentro de las restricciones actuales: Laravel ≥ 13.46, Livewire ≥ 4.4.9, Symfony ≥ 8.1.12 (`http-foundation`, `http-kernel`, `routing`, `mime`, `mailer`), Guzzle ≥ 7.17.4, Carbon, commonmark, Pint y Vite ≥ 8.3.3; `npm audit fix` para `ws`. Criterio: `composer audit` y `npm audit` sin avisos aplicables, suite completa y `npm run build` en verde. Si una actualización rompe la suite, se corrige o se documenta el bloqueo con evidencia; no se baja ninguna versión.

**S5 (P2-09) — Transición con lock.** `OrderStatusService::transition` bloquea la fila (`lockForUpdate`) y revalida el estado dentro de la transacción; una transición calculada sobre un modelo obsoleto no revive un pedido cancelado. Test: modelo con `pendiente_de_pago` en memoria, fila ya `cancelado` en BD → `RuntimeException`, fila sigue `cancelado` y stock intacto; las transiciones normales siguen funcionando.

**S6 (P2-19) — Enlace de recuperación con host canónico.** El correo de restablecimiento usa el host de `APP_URL`, no el Host/`X-Forwarded-Host` del request. `URL::forceRootUrl(config('app.url'))` y validación de host; la actualización de Symfony de S4 cubre el CVE. Test: `POST /recuperar-contrasena` con `X-Forwarded-Host: evil.example` genera un enlace con el host configurado y sin `evil.example`; el flujo normal sigue enviando el correo.

**S7 (P2-29) — Imagen de «Niños».** Las tres imágenes de categoría viven en un único punto configurable (`config/storefront.php`); la URL rota de «Niños» se sustituye por un asset vigente (200 verificado: `pink-dial.jpg` de Loto Kids Rosa) y la home renderiza las tres. Test: la config declara exactamente caballero/dama/ninos con URLs HTTPS de Cloudinary no vacías; la home contiene las tres URLs; no se hacen peticiones HTTP a terceros en la suite. Nota: `DemoCatalogSeeder` usa la misma URL rota en el producto «Loto Kids Dinosaurio Azul»; queda como follow-up fuera de S7 (no se inventa un asset para ese producto).

## Tasks

| ID | Hallazgo | Ruta | Estado |
|---|---|---|---|
| T1 | P2-04 | inline | hecho — `1e49d69` + refinamiento, 16 tests focales, suite 794/794 |
| T2 | P2-05 | inline | hecho — `64d3dd1`, 7+3 focal, suite 804/804 |
| T3 | P2-06 | inline | hecho — 5 focal, suite 809/809 |
| T4 | P2-09 | inline | pendiente |
| T5 | P2-19 | inline | pendiente |
| T6 | P2-29 | inline | pendiente |
| T7 | P2-07 | inline | pendiente |

## Log

**L1 — Dueño (2026-12-15):** "ok adelante" (tras el resumen de los 7 P2 pendientes: P2-04, P2-05, P2-06, P2-07, P2-09, P2-19 y P2-29).

**L2 — Dueño (2026-12-15):** P2-04: "TTL 48 h con cancelación y restock (Recommended)".

**L3 — Exploración (2026-12-15):** base `origin/main` `f6d7f3c`, suite 778/778. Versiones instaladas: Laravel 13.33.0, Livewire 4.4.6, Symfony 8.1.7/8.1.6, Guzzle 7.15.5, Vite 8.3.1. `composer audit` reporta avisos en Laravel, Livewire, Symfony, Guzzle, Carbon, commonmark y Pint; `npm audit` reporta `ws` alto y Vite. La URL de «Niños» sigue en 404; `pink-dial.jpg` (Loto Kids Rosa) responde 200 y se usa como reemplazo. `POST /register` sigue sin throttle; `OrderStatusService::transition` sigue sin lock; no hay `TrustHosts` ni `forceRootUrl`.

**L4 — T1 cerrado (2026-12-15):** RED observado en `tests/Feature/ExpireContraentregaOrdersTest.php` (8 errores por comando inexistente + 1 fallo de schedule), luego GREEN 9/9 y suite completa 787/787 (6.289 aserciones). Implementado: `services.contraentrega.pending_ttl_hours` (default 48), `OrderCancellationService::expireContraentregaPending()` con revalidación bajo lock (contraentrega + pendiente + sin abono), comando `orders:expire-contraentrega-pending` y schedule `hourly()->withoutOverlapping()`. Commit `1e49d69`.

**L5 — Verificación independiente de T1 (2026-12-15):** veredicto `pass with advisories`, sin blockers. Reprodujo RED en baseline, 9/9 focal, 787/787 suite, borde 48 h exacto, 120 pedidos por chunks, filas protegidas byte-idénticas y `withoutOverlapping`. Advertencia real: los pedidos contraentrega con envío gratis (subtotal ≥ 500.000) no tienen abono que confirmar y el admin no puede confirmarlo (`shipping_cost > 0`); con el filtro original se habrían cancelado a las 48 h pedidos legítimos. Decisión de implementación: el lote usa el predicado canónico `Order::requiresAdvance()` (contraentrega + `shipping_cost > 0`); los pedidos con envío gratis quedan fuera del TTL. Se añadió el test de regresión del verificador (`ExpireContraentregaOrdersRegressionTest`, 6 tests) adaptado a la cohorte con abono. Advertencias cosméticas corregidas: docblock huérfano de `markCancelled`.

**L6 — T1 refinado (2026-12-15):** focal 10/10 + regresión 6/6, suite completa 794/794 (6.325 aserciones). Commit de refinamiento y regresión: `d78e264`.

**L7 — T2 cerrado (2026-12-15):** RED con 5 fallos en `tests/Feature/CheckoutIdempotencyTest.php` (mismo token crea dos pedidos, columna ausente, token inválido ignorado, token de sesión ausente, botón sin atributo), GREEN 7/7. Implementado: migración `orders.checkout_token` uuid nullable con índice único, token de intento en sesión (`checkout.attempt`), `CheckoutService::confirm/confirmWompi` aceptan la clave opcional y devuelven el pedido existente (fast path + re-chequeo tras los locks + captura de la violación 23505), rotación del token tras el éxito, correo solo para el pedido recién creado (`wasRecentlyCreated`) y botón con `wire:loading.attr="disabled"`. Suite completa 801/801 (6.353 aserciones). Commit: `64d3dd1`.

**L8 — Verificación independiente de T2 (2026-12-15):** veredicto `pass`, sin blockers ni advertencias. Reprodujo RED en baseline (5 fallos), 7/7 focal, `CheckoutTest` 18/18, `WompiPaymentTest` 40/40, `OrderTransactionalEmailsTest` 29/29 y suite 801/801. Probó la carrera real con dos procesos: mismo carrito y token → un solo pedido y un solo descuento; productos distintos con el mismo token → un ganador y el perdedor sin tocar stock; camino 23505 determinista devuelve el ganador y revierte la transacción perdedora (stock y carrito intactos); duplicado no reenvía correo; replay con token viejo y carrito repuesto devuelve el pedido existente; rotación de token y atributos del botón verificados. Se añadió su regresión (`CheckoutIdempotencyVerifierRegressionTest`, 3 tests). Suite completa 804/804 (6.375 aserciones).

**L9 — T3 cerrado (2026-12-15):** RED observado en `tests/Feature/Auth/RegistrationThrottleTest.php` (el formulario no tenía `name="website"` y el throttle no existía), GREEN 5/5. Implementado: limiter nombrado `register` en `AppServiceProvider` (5/hora por IP y 5/hora por correo cuando viene), ruta `POST /register` con `throttle:register`, honeypot `website` en el controlador con respuesta idéntica al éxito (sesión + redirect, sin verificación, correo ni consentimiento) y campo oculto en `resources/views/auth/register.blade.php` (`tabindex="-1"`, `aria-hidden="true"`, `autocomplete="off"`). Registro legítimo intacto. Suite completa 809/809 (6.409 aserciones). Commit: `0f062d0`.

**L10 — Verificación independiente de T3 (2026-12-15):** veredicto `pass with advisories`, sin blockers. Reprodujo RED en baseline (4 de 5 fallos), 5/5 focal, `RegistrationTest` 20/20, `ConsentTest` 24/24 y suite 809/809; confirmó 429 con `Retry-After`, límite por correo insensible a mayúsculas, ventana que se reinicia tras 60 min, honeypot con respuesta byte-idéntica al éxito y cero filas/correos, y el throttle solo en el POST. Regresión añadida: `RegistrationThrottleVerifierRegressionTest` (13 tests). Advertencia change-caused corregida: entradas con forma de array (`email[]`, `website[]`) producían 500 por "Array to string conversion" donde el baseline devolvía 302; el limiter ignora la clave de correo no-string y el honeypot trata un array como bot. Advertencias aceptadas: (a) `bootstrap/app.php` confía en cualquier proxy (`trustProxies(at: '*')`, preexistente) y `$request->ip()` es falsificable con X-Forwarded-For, lo que debilita el límite por IP — afecta también al throttle del login y es decisión del dueño; (b) el honeypot se comprueba después de la validación, así que un bot con datos inválidos recibe el redirect de validación (sin efectos secundarios); (c) un honeypot no crea fila pendiente, así que en `/register/verify` el mensaje difiere del flujo legítimo. Suite completa 822/822 (6.502 aserciones).
