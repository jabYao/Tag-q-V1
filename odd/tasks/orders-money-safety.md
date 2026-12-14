# Órdenes y dinero — bloque P1

**Objetivo:** corregir P1-01, P1-02 y P1-03 de `odd/audits/2026-11-25/auditoria.md` (rama `feature/legal-colombia`, PR #3).
**Rama:** `fix/orders-money-safety`, desde `origin/main`. PR independiente.
**Entrega:** commits por unidad, test RED→GREEN, verificación independiente por tocar dinero, CI antes de marcar `[x]`.
**Runner:** `php artisan test` contra PostgreSQL (`tagq_testing`).

## Specs

**S1 (P1-01) — Cancelación con reembolso solo admin.** El empleado conserva la cancelación de pedidos que no mueven dinero. Si la cancelación implica un reembolso Wompi (pedido pagado y método Wompi), el empleado recibe 403, el pedido no cambia y no se llama a Wompi. El admin conserva el comportamiento actual: cancelar+reembolsar y el endpoint de reembolso. Decisión del dueño (2026-12-11): "modificar para que empleados no puedan hacer reembolso".

**S2 (P1-02) — `pagado` manual solo admin, con motivo y registro.** `pendiente_de_pago → pagado` para un pedido Wompi sin transacción confirmada se bloquea. El empleado no puede en ningún caso. El admin puede solo con override explícito y motivo obligatorio, y el override queda registrado de forma auditable. Los pedidos de otros métodos de pago no cambian de comportamiento.

**S3 (P1-03) — Pago aprobado después del cierre por TTL.** Antes de cancelar por TTL, el sistema consulta el estado real de la transacción en Wompi y solo cancela si sigue pendiente; si ya está aprobada, aplica el pago. Un `APPROVED` que aun así llegue sobre un pedido cancelado se marca como pago huérfano, alerta al admin y queda disponible para reembolso manual; nunca se ignora en silencio. Sin reembolso automático. Decisión del dueño (2026-12-11): aprobada la recomendación "consultar a Wompi antes de expirar + huérfano con alerta y reembolso manual".

## Tasks

| ID | Hallazgo | Ruta | Estado |
|---|---|---|---|
| T1 | P1-01 | inline | ✅ `021e123` — RED observado (302), 783/783 en verde, verificación independiente `pass` con advisory TOCTOU cerrado en el servicio |
| T2 | P1-02 | inline | ✅ `—` — RED (el panel aceptaba `pagado` Wompi sin error), 793/793 en verde, verificación independiente `pass` con blocker de `paid_manual_reason` corregido y recheck `pass` |
| T3 | P1-03 | inline | pendiente |

## Log

**L1 — Dueño (2026-12-11):** "es decir lo que vas a hacer es modificar para que empleados no puedan hacer reembolso?" · "bueno ,adelante".

**L2 — T1 / P1-01 (2026-12-11):** RED: empleado con pedido Wompi pagado por `PATCH /admin/orders/{order}/cancel` recibía 302 y disparaba el reembolso; el test nuevo `test_empleado_no_puede_disparar_un_reembolso_por_la_ruta_de_cancelacion` falló con 302 vs 403. Fix: `OrderCancellationService::requiresRefund()` reutilizado por el controlador (403 temprano) y `cancel($order, $mayRefund)` que lanza `AuthorizationException` si el pedido cambia a pagado Wompi entre el binding y la relectura (cierra el TOCTOU que señaló el verificador). Probe extra del verificador: fila intacta tras el 403. Verificación independiente: `pass` en todas las cláusulas de S1, con 4 probes durables convertidos en regresiones (`test_empleado_cancela_pendiente_wompi_sin_llamar_a_wompi`, `test_empleado_cancela_contraentrega_pagado_sin_mover_dinero`, `test_empleado_403_en_pagado_wompi_deja_la_fila_intacta`, `test_empleado_403_en_pagado_wompi_sin_transaction_id`). Suite 783/783. Commit `—`.

**L3 — T2 / P1-02 (2026-12-11):** RED: con los 7 tests nuevos, el panel aceptaba `pendiente_de_pago → pagado` de un pedido Wompi sin webhook (el test del empleado fallaba con "Session is missing expected key [errors]"). Fix: `OrderStatusService::requiresAdminOverride()` + `transition($order, $to, ?User $actor, ?string $overrideReason)` con admin obligatorio, motivo obligatorio y registro `paid_manual_at/by_id/reason`; el controlador valida `override_reason` y pasa el actor; la vista oculta el botón «Pagado» al empleado y pide el motivo al admin, y muestra el registro en la sección Pago. Un test existente (`ContraentregaAdvanceTest::test_el_envio_gratis_y_wompi_avanzan_sin_abono`) codificaba justo el comportamiento prohibido: se adaptó al contrato nuevo (admin + motivo) sin tocar el caso de envío gratis. Verificación independiente: `pass` en las 5 cláusulas de S2, con un blocker real — `paid_manual_reason` era `varchar(255)` mientras validación/UI aceptaban 500 y un motivo de 300 caracteres rompía con SQLSTATE. Corrección: columna `string(..., 500)` + 4 regresiones del verificador (`test_admin_puede_usar_un_motivo_de_500_caracteres`, `test_admin_no_puede_marcar_pagado_con_un_motivo_en_blanco`, `test_webhook_tardio_no_pisa_el_registro_manual`, `test_el_servicio_rechaza_el_override_sin_actor_o_de_empleado`). Recheck del blocker: `pass` (255/256/300/500 guardan y 501 lo rechaza la validación, fila byte-idéntica en cada rechazo). Suite 793/793. Commit `—`.
