<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\OrderCancellationService;
use App\Services\OrderNotificationService;
use App\Services\OrderStatusService;
use App\Support\RefundStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Panel administrativo de pedidos (partes 3 y 4).
 *
 * Listado paginado con filtro de estado y búsqueda por código o email del
 * usuario, detalle del pedido con items/envío, avance del flujo operativo y
 * las salidas de cancelación/reembolso. Solo admin y empleado acceden
 * (protegido por middleware en las rutas).
 *
 * Wompi sigue siendo la fuente autoritativa de los pagos en línea; la
 * cancelación de contraentrega o sin pago y el reembolso de un pago Wompi se
 * delegan en OrderCancellationService, que restaura el stock una sola vez.
 *
 * Cada salida efectiva del flujo dispara su correo transaccional: en
 * preparación, enviado y entregado al avanzar el estado, cancelado o reembolso
 * aprobado al completarse la cancelación. El envío está atado a la transición
 * efectiva (una transición inválida o un pedido ya resuelto devuelve error o no
 * cambia, así que no reenvía correo) y nunca puede romper ni revertir la
 * operación.
 */
class OrderController extends Controller
{
    public function __construct(
        private OrderStatusService $statuses,
        private OrderCancellationService $cancellations,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(OrderStatusService::STATUSES)],
            'q' => ['nullable', 'string', 'max:255'],
        ]);

        $orders = Order::query()
            ->with(['user', 'items.product'])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, function ($query, $term) {
                // Código del pedido o email del usuario (los invitados no tienen usuario).
                $query->where(function ($inner) use ($term) {
                    $inner->where('code', 'like', "%{$term}%")
                        ->orWhereHas('user', fn ($user) => $user->where('email', 'like', "%{$term}%"));
                });
            })
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $countsByStatus = Order::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statusCounts = collect(OrderStatusService::STATUSES)
            ->mapWithKeys(fn (string $status): array => [$status => (int) ($countsByStatus[$status] ?? 0)]);

        $openStatuses = ['pendiente_de_pago', 'pagado', 'en_preparacion', 'enviado'];

        return view('admin.orders.index', [
            'orders' => $orders,
            'filters' => $filters,
            'statuses' => OrderStatusService::STATUSES,
            'statusLabels' => OrderStatusService::LABELS,
            'statusCounts' => $statusCounts,
            'openCount' => (int) $statusCounts->only($openStatuses)->sum(),
            'totalCount' => Order::count(),
            'toShipCount' => (int) $statusCounts->only(['pagado', 'en_preparacion'])->sum(),
        ]);
    }

    public function show(Order $order): View
    {
        $order->load(['user', 'items.product', 'advanceConfirmedBy', 'paidManualBy']);

        $isAdmin = (bool) auth()->user()?->isAdmin();
        $paidOverrideRequired = $this->statuses->requiresAdminOverride($order, 'pagado');

        // Un reembolso en curso congela el avance operativo en el panel.
        $availableTransitions = RefundStatus::isPending($order->refund_status)
            ? []
            : $this->statuses->availableTransitions((string) $order->status);

        // El empleado no puede marcar pagado un pedido Wompi sin webhook: el
        // botón no se le ofrece (el servicio lo rechaza igualmente).
        if ($paidOverrideRequired && ! $isAdmin) {
            $availableTransitions = array_values(array_filter(
                $availableTransitions,
                fn (string $target): bool => $target !== 'pagado'
            ));
        }

        return view('admin.orders.show', [
            'order' => $order,
            'statuses' => OrderStatusService::STATUSES,
            'statusLabels' => OrderStatusService::LABELS,
            'availableTransitions' => $availableTransitions,
            // El motivo del override solo se pide al admin que puede usarlo.
            'paidOverrideRequired' => $paidOverrideRequired && $isAdmin,
            'canCancel' => $this->cancellations->canCancel($order),
            // Reembolsar es exclusivo del admin: el empleado no ve el botón.
            'canRefund' => $this->cancellations->canRefund($order) && $isAdmin,
            // Confirmar el abono es exclusivo del admin: el empleado no lo ve.
            'canConfirmAdvance' => $order->requiresAdvance()
                && $order->status === OrderStatusService::STATUS_PENDING
                && ! $order->hasConfirmedAdvance()
                && $isAdmin,
            'refundStatusLabel' => RefundStatus::label($order->refund_status),
        ]);
    }

    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(OrderStatusService::STATUSES)],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->statuses->transition(
                $order,
                $data['status'],
                $request->user(),
                $data['override_reason'] ?? null
            );
        } catch (\RuntimeException $e) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->withErrors(['status' => $e->getMessage()]);
        }

        $this->notifyStatusChange($order, $data['status']);

        return redirect()
            ->route('admin.orders.show', $order)
            ->with('success', 'Estado del pedido actualizado.');
    }

    /**
     * Confirma el abono de envío de un pedido contraentrega.
     *
     * El cliente transfiere el abono (Nequi o cuenta bancaria) y el admin
     * registra la confirmación; sin ella el pedido no avanza a pagado. La
     * actualización es condicional para que dos confirmaciones simultáneas no
     * sobrescriban la evidencia original.
     */
    public function confirmAdvance(Order $order): RedirectResponse
    {
        $confirmed = Order::whereKey($order->getKey())
            ->whereNull('advance_confirmed_at')
            ->where('status', OrderStatusService::STATUS_PENDING)
            ->where('payment_method', CheckoutService::PAYMENT_METHOD)
            ->where('shipping_cost', '>', 0)
            ->update([
                'advance_confirmed_at' => now(),
                'advance_confirmed_by_id' => auth()->id(),
            ]);

        if ($confirmed === 0) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->withErrors(['advance' => 'Este pedido no requiere abono, ya fue confirmado o no está pendiente de pago.']);
        }

        return redirect()
            ->route('admin.orders.show', $order)
            ->with('success', 'Abono de envío confirmado. El pedido puede avanzar a pagado.');
    }

    /**
     * Cancela un pedido sin pago o pagado con contraentrega (restaura el stock).
     *
     * Un pedido Wompi pagado no se marca cancelado: se reembolsa (ver refund).
     * Cancelar un pago en línea dispara dinero, así que exige admin aunque la
     * ruta de cancelación esté abierta al empleado para el resto de casos.
     */
    public function cancel(Order $order): RedirectResponse
    {
        $isAdmin = (bool) auth()->user()?->isAdmin();

        if ($this->cancellations->requiresRefund($order) && ! $isAdmin) {
            abort(403);
        }

        try {
            $updated = $this->cancellations->cancel($order, $isAdmin);
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            abort(403);
        } catch (\RuntimeException $e) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->withErrors(['order' => $e->getMessage()]);
        }

        // Un pago Wompi se resuelve con reembolso asíncrono, no como
        // cancelación: el correo de reembolso lo envía el servicio solo cuando
        // Wompi confirma APPROVED.
        if ((string) $updated->status === 'reembolsado') {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', 'Reembolso aprobado por Wompi. El pedido quedó reembolsado.');
        }

        if (RefundStatus::isPending($updated->refund_status)) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', 'Solicitud de reembolso enviada a Wompi. El pedido sigue pagado mientras Wompi confirma.');
        }

        app(OrderNotificationService::class)->notifyCancelled($updated);

        return redirect()
            ->route('admin.orders.show', $order)
            ->with('success', 'Pedido cancelado y stock restaurado.');
    }

    /**
     * Reembolsa un pedido Wompi pagado a través del contrato oficial de Wompi.
     *
     * La llamada a Wompi es asíncrona: un PENDING deja el pedido pagado con el
     * reembolso en curso y un fallo definitivo se informa sin romper la vista.
     */
    public function refund(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $updated = $this->cancellations->refund($order, $data['reason'] ?? null);
        } catch (\RuntimeException $e) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->withErrors(['order' => $e->getMessage()]);
        }

        if ((string) $updated->status === 'reembolsado') {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', 'Reembolso aprobado por Wompi. El pedido quedó reembolsado.');
        }

        if (RefundStatus::isPending($updated->refund_status)) {
            $message = (string) $updated->status === 'cancelado'
                ? 'Solicitud de reembolso enviada a Wompi. El pago huérfano sigue registrado mientras Wompi confirma.'
                : 'Solicitud de reembolso enviada a Wompi. El pedido sigue pagado mientras Wompi confirma.';

            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', $message);
        }

        return redirect()
            ->route('admin.orders.show', $order)
            ->withErrors(['order' => $updated->refund_error ?? 'Wompi no aprobó el reembolso.']);
    }

    /**
     * Envía el correo del estado operativo alcanzado, si tiene uno asociado.
     *
     * Se llama solo después de una transición efectiva; el resto de estados no
     * notifica por este canal (el pago aprobado lo notifica Wompi por webhook).
     * Un solo estado notifica por cada transición aplicada, así que un pedido ya
     * resuelto no reenvía correo.
     */
    private function notifyStatusChange(Order $order, string $status): void
    {
        $notifications = app(OrderNotificationService::class);

        if ($status === 'en_preparacion') {
            $notifications->notifyInPreparation($order);

            return;
        }

        if ($status === 'enviado') {
            $notifications->notifyShipped($order);

            return;
        }

        if ($status === 'entregado') {
            $notifications->notifyDelivered($order);
        }
    }
}
