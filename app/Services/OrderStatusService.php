<?php

namespace App\Services;

use App\Models\Order;
use App\Support\RefundStatus;
use Illuminate\Support\Facades\DB;

/**
 * Transiciones de estado del pedido para el panel administrativo.
 *
 * Centraliza el flujo operativo permitido y concentra en un solo lugar la
 * decisión de qué avance es válido. En esta parte solo se permite el flujo
 * operativo:
 *
 *   pendiente_de_pago → pagado → en_preparacion → enviado → entregado
 *
 * Cada estado admite únicamente su sucesor inmediato: no hay retrocesos ni
 * saltos. Las transiciones de cancelación, reembolso y restock corresponden a
 * la parte 4 y no se implementan aquí.
 *
 * Wompi sigue siendo la fuente autoritativa de los pagos en línea a través de
 * su webhook; el panel solo puede avanzar el flujo operativo, incluida la
 * confirmación de contraentrega de `pendiente_de_pago` a `pagado`.
 *
 * Un pedido contraentrega con abono de envío pendiente no avanza a `pagado`
 * hasta que el administrador confirme la transferencia del abono.
 */
class OrderStatusService
{
    /** Todos los estados válidos del pedido (coinciden con el enum de la tabla). */
    public const STATUSES = [
        'pendiente_de_pago',
        'pagado',
        'en_preparacion',
        'enviado',
        'entregado',
        'cancelado',
        'reembolsado',
    ];

    /**
     * Etiquetas visibles del flujo. Son parte de la operación diaria: no se
     * traducen ni se abrevian en la interfaz.
     *
     * @var array<string, string>
     */
    public const LABELS = [
        'pendiente_de_pago' => 'Pendiente de pago',
        'pagado' => 'Pagado',
        'en_preparacion' => 'En preparación',
        'enviado' => 'Enviado',
        'entregado' => 'Entregado',
        'cancelado' => 'Cancelado',
        'reembolsado' => 'Reembolsado',
    ];

    /** Estado inicial del flujo operativo. */
    public const STATUS_PENDING = 'pendiente_de_pago';

    /**
     * Etiqueta visible para un estado; conserva el valor crudo si es desconocido.
     */
    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? $status;
    }

    /**
     * Flujo operativo permitido: cada estado apunta a su único sucesor.
     *
     * Los estados terminales y los resueltos por fuera del panel (`cancelado`,
     * `reembolsado`) no tienen salida en esta parte.
     *
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'pendiente_de_pago' => ['pagado'],
        'pagado' => ['en_preparacion'],
        'en_preparacion' => ['enviado'],
        'enviado' => ['entregado'],
        'entregado' => [],
        'cancelado' => [],
        'reembolsado' => [],
    ];

    /**
     * ¿Es válido avanzar del estado `$from` al estado `$to`?
     */
    public function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * Estados alcanzables desde `$from` en el flujo operativo.
     *
     * @return list<string>
     */
    public function availableTransitions(string $from): array
    {
        return self::TRANSITIONS[$from] ?? [];
    }

    /**
     * Aplica la transición al pedido o falla con un mensaje en español.
     *
     * @throws \RuntimeException si la transición no pertenece al flujo operativo
     */
    public function transition(Order $order, string $to): void
    {
        // Bloquea la fila y revalida el estado real dentro de la transacción:
        // una cancelación o un webhook concurrente pudo cambiar la fila entre
        // la lectura del panel y este guardado. Sin el lock, el modelo
        // obsoleto revivía un pedido cancelado con el stock ya restaurado.
        DB::transaction(function () use ($order, $to): void {
            $locked = Order::whereKey($order->getKey())->lockForUpdate()->first();

            if (! $locked) {
                throw new \RuntimeException('El pedido no existe.');
            }

            $from = (string) $locked->status;

            // Un reembolso en curso bloquea el avance operativo: el pedido no debe
            // prepararse ni enviarse mientras Wompi no confirme la devolución.
            if (RefundStatus::isPending($locked->refund_status)
                && in_array($to, ['en_preparacion', 'enviado', 'entregado'], true)) {
                throw new \RuntimeException(
                    'El pedido tiene un reembolso en curso; no se puede avanzar hasta que Wompi lo confirme.'
                );
            }

            if (! $this->canTransition($from, $to)) {
                throw new \RuntimeException(
                    "Transición de estado inválida: no se puede pasar de «{$from}» a «{$to}»."
                );
            }

            if (in_array($to, ['pagado', 'en_preparacion'], true)
                && $locked->requiresAdvance()
                && ! $locked->hasConfirmedAdvance()) {
                throw new \RuntimeException(
                    'El pedido contraentrega requiere confirmar el abono de envío antes de avanzar.'
                );
            }

            $locked->status = $to;
            $locked->save();

            // El llamador recibe el modelo con el estado y datos ya bloqueados.
            $order->refresh();
        });
    }
}
