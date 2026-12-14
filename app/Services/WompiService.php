<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Support\OrderLink;
use App\Support\RefundStatus;
use App\Support\WompiRefundResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Integración Wompi Sandbox con Web Checkout.
 *
 * Construye el formulario de Web Checkout (public key, referencia, monto en
 * centavos, moneda, firma de integridad y redirect URL) y valida/aplica los
 * eventos que Wompi envía por webhook: firma del evento, resolución del pedido y
 * coincidencia exacta de monto antes de mover estado o stock.
 *
 *   - `transaction.updated`: el pedido se resuelve por su referencia (código
 *     TAG-) y se exige monto (`total * 100`) y moneda.
 *   - `refund.updated`: el pedido se resuelve por
 *     `data.refund.transaction_id` contra `orders.wompi_transaction_id` y solo
 *     se exige el monto (el evento de reembolso no trae moneda). Un reembolso
 *     APPROVED marca el pedido pagado como `reembolsado`, guarda
 *     `wompi_refund_id` y restaura el stock una sola vez; DECLINED/ERROR/
 *     CANCELLED y los duplicados dejan el pedido pagado y el stock intacto. El
 *     webhook nunca llama a la API de Wompi: el reembolso ya ocurrió y el evento
 *     solo lo confirma.
 *
 * También centraliza la cancelación segura de un pedido pendiente
 * (`cancelPendingOrder`), que restaura el stock una sola vez bajo
 * `lockForUpdate`: la usa el webhook ante un rechazo y el cierre de pedidos
 * vencidos (`orders:expire-wompi-pending`) cuando el webhook nunca llega.
 *
 * Nunca expone ni registra `WOMPI_PRIVATE_KEY` ni `WOMPI_EVENTS_SECRET`: solo
 * viajan al navegador la public key, la firma derivada y los datos públicos del
 * pedido. El monto viaja en centavos (`total COP * 100`).
 *
 * Referencias oficiales:
 * - Widget Checkout (integrado): se instancia en el navegador con
 *   `new WidgetCheckout({ publicKey, currency, amountInCents, reference,
 *   signature: { integrity }, redirectUrl }).open(callback)` y el script oficial
 *   se carga desde https://checkout.wompi.co/widget.js.
 * - Web Checkout clásico (respaldo manual): se envía un GET a
 *   https://checkout.wompi.co/p/ con public-key, currency, amount-in-cents,
 *   reference, signature:integrity y redirect-url.
 * - Firma de integridad: sha256(reference + amount_in_cents + currency + integrity_secret).
 * - Firma de eventos: sha256(concat(signature.properties) + timestamp + events_secret).
 */
class WompiService
{
    /** URL del Web Checkout de Wompi (misma para sandbox y producción). */
    public const WEB_CHECKOUT_URL = 'https://checkout.wompi.co/p/';

    /** Wompi recibe montos en centavos; el sitio maneja COP enteros sin decimales. */
    public const CENTS_FACTOR = 100;

    public const CURRENCY = 'COP';

    /** Estados de transacción que aprueban el pago. */
    public const STATUS_APPROVED = 'APPROVED';

    /** Estados de transacción que cancelan el pedido y liberan el stock. */
    public const STATUS_CANCELLED = ['DECLINED', 'ERROR', 'VOIDED', 'EXPIRED'];

    /** Nombre oficial del evento de transacción. */
    public const EVENT_TRANSACTION_UPDATED = 'transaction.updated';

    /** Nombre oficial del evento de reembolso. */
    public const EVENT_REFUND_UPDATED = 'refund.updated';

    /**
     * Estado de reembolso que aprueba: solo este mueve el pedido. El resto
     * (DECLINED/ERROR/CANCELLED y cualquier valor desconocido) lo deja pagado.
     */
    public const REFUND_STATUS_APPROVED = 'APPROVED';

    public const REFUND_STATUS_PENDING = 'PENDING';

    public const REFUND_STATUS_DECLINED = 'DECLINED';

    public const REFUND_STATUS_ERROR = 'ERROR';

    public const REFUND_STATUS_CANCELLED = 'CANCELLED';

    /** Tiempo máximo de espera de la API de reembolsos, en segundos. */
    public const REFUND_TIMEOUT_SECONDS = 10;

    /** Tiempo máximo de espera de la consulta de transacciones, en segundos. */
    public const TRANSACTION_TIMEOUT_SECONDS = 10;

    /** Estados de pedido usados en la transición del webhook. */
    private const ORDER_PENDING = 'pendiente_de_pago';

    private const ORDER_PAID = 'pagado';

    private const ORDER_CANCELLED = 'cancelado';

    private const ORDER_REFUNDED = 'reembolsado';

    /** Minutos de espera por defecto antes de cerrar un pedido Wompi sin pago. */
    public const PENDING_TTL_DEFAULT_MINUTES = 30;

    /** Clave de configuración de la TTL del cierre automático. */
    private const PENDING_TTL_CONFIG = 'services.wompi.pending_ttl_minutes';

    /**
     * Id de la transacción del último evento cuya firma y monto se validaron.
     *
     * El controlador del webhook (`WompiWebhookController`) invoca
     * `verifyEventAmount` inmediatamente antes de `applyTransactionStatus`, así
     * que el servicio recuerda el id aquí para persistirlo en el pedido sin
     * cambiar la firma pública que ya consume ese controlador. Una respuesta
     * distinta de 200 no llega a `applyTransactionStatus`, por lo que el id
     * recordado solo se guarda cuando el evento ya pasó todas las validaciones.
     */
    private ?string $verifiedEventTransactionId = null;

    /*
    |--------------------------------------------------------------------------
    | Configuración
    |--------------------------------------------------------------------------
    */

    public function isCheckoutConfigured(): bool
    {
        return $this->publicKey() !== '' && $this->integritySecret() !== '';
    }

    public function isEventConfigured(): bool
    {
        return $this->eventsSecret() !== '';
    }

    /**
     * @throws \RuntimeException si falta la public key o el secreto de integridad
     */
    public function assertCheckoutConfigured(): void
    {
        if (! $this->isCheckoutConfigured()) {
            throw new \RuntimeException('El pago con Wompi no está disponible en este momento.');
        }
    }

    /**
     * @throws \RuntimeException si falta el secreto de eventos
     */
    public function assertEventConfigured(): void
    {
        if (! $this->isEventConfigured()) {
            throw new \RuntimeException('La confirmación de pagos de Wompi no está disponible en este momento.');
        }
    }

    /**
     * URL del Web Checkout. Configurable por `services.wompi.checkout_url` y con
     * la URL oficial como valor por defecto.
     */
    public function checkoutUrl(): string
    {
        $configured = config('services.wompi.checkout_url');

        return is_string($configured) && $configured !== '' ? $configured : self::WEB_CHECKOUT_URL;
    }

    /**
     * URL pública del pedido con su token de acceso.
     *
     * Se usa para navegar al cliente desde el callback del widget, con el
     * esquema y host del request actual: funciona en local (http) y en
     * producción (https). El token impide leer el pedido cambiando el código.
     */
    public function publicOrderUrl(Order $order): string
    {
        return OrderLink::url($order);
    }

    /**
     * URL de retorno tras pagar, o null si no hay una URL https válida.
     *
     * Wompi exige una URL de retorno absoluta https. Se usa el dominio de
     * `config('app.url')` cuando ya es https y, en su defecto, el host del
     * request actual solo si llegó por https (por ejemplo, un túnel de
     * desarrollo). En local por http devuelve null y el llamador omite el
     * parámetro: el callback del widget sigue navegando a `publicOrderUrl()`.
     *
     * El destino es la página del pedido, no `/checkout`. El token va en el
     * path porque Wompi agrega `?id=<transacción>` al volver y un query extra
     * invalidaría una URL firmada de Laravel.
     */
    public function redirectUrl(Order $order): ?string
    {
        $base = $this->httpsBase();

        if ($base === null) {
            return null;
        }

        return $base.OrderLink::path($order);
    }

    /**
     * Base https pública: APP_URL configurada o, en su defecto, el request
     * seguro actual (túnel de desarrollo).
     */
    private function httpsBase(): ?string
    {
        $appUrl = rtrim((string) config('app.url'), '/');

        if (str_starts_with($appUrl, 'https://')) {
            return $appUrl;
        }

        $request = request();

        if ($request instanceof Request && $request->isSecure()) {
            return $request->getSchemeAndHttpHost();
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Web Checkout
    |--------------------------------------------------------------------------
    */

    /**
     * Firma de integridad SHA-256 del Web Checkout.
     *
     * @throws \RuntimeException si Wompi no está configurado
     */
    public function integritySignature(string $reference, int $amountInCents, ?string $currency = null): string
    {
        $this->assertCheckoutConfigured();

        return hash('sha256', $reference.$amountInCents.($currency ?? self::CURRENCY).$this->integritySecret());
    }

    /**
     * Parámetros del formulario de Web Checkout clásico, listos para enviar al
     * navegador. Se conserva como respaldo manual del widget.
     *
     * Solo incluye `redirect-url` cuando hay una URL de retorno https válida
     * (ver `redirectUrl()`); en entornos locales el parámetro se omite.
     *
     * No incluye private key, integrity secret ni events secret.
     *
     * @return array<string, string|int>
     *
     * @throws \RuntimeException si Wompi no está configurado
     */
    public function buildCheckoutPayload(Order $order): array
    {
        $this->assertCheckoutConfigured();

        $reference = (string) $order->code;
        $amountInCents = $this->amountInCents($order);

        $payload = [
            'public-key' => $this->publicKey(),
            'currency' => self::CURRENCY,
            'amount-in-cents' => $amountInCents,
            'reference' => $reference,
            'signature:integrity' => $this->integritySignature($reference, $amountInCents),
        ];

        $redirectUrl = $this->redirectUrl($order);

        if ($redirectUrl !== null) {
            $payload['redirect-url'] = $redirectUrl;
        }

        return $payload;
    }

    /**
     * Configuración pública del Widget Checkout de Wompi para el pedido.
     *
     * Devuelve exclusivamente lo que viaja al navegador, con las claves camelCase
     * que espera `new WidgetCheckout(config)`: `publicKey`, `currency`,
     * `amountInCents`, `reference`, `signature.integrity` y, cuando existe,
     * `redirectUrl`.
     *
     * Nunca incluye `private_key`, `integrity_secret` ni `events_secret`.
     *
     * `redirectUrl` solo aparece cuando hay una URL de retorno https válida
     * (ver `redirectUrl()`); en entornos locales la clave se omite.
     *
     * @return array{publicKey: string, currency: string, amountInCents: int, reference: string, signature: array{integrity: string}, redirectUrl?: string}
     *
     * @throws \RuntimeException si Wompi no está configurado
     */
    public function buildWidgetPayload(Order $order): array
    {
        $this->assertCheckoutConfigured();

        $reference = (string) $order->code;
        $amountInCents = $this->amountInCents($order);

        $payload = [
            'publicKey' => $this->publicKey(),
            'currency' => self::CURRENCY,
            'amountInCents' => $amountInCents,
            'reference' => $reference,
            'signature' => [
                'integrity' => $this->integritySignature($reference, $amountInCents),
            ],
        ];

        $redirectUrl = $this->redirectUrl($order);

        if ($redirectUrl !== null) {
            $payload['redirectUrl'] = $redirectUrl;
        }

        return $payload;
    }

    /**
     * URL del Web Checkout clásico con los parámetros públicos del pedido.
     *
     * Es el respaldo manual cuando el widget no puede cargarse: nunca se navega
     * a ella automáticamente, solo la abre el usuario desde "Abrir Wompi".
     *
     * @throws \RuntimeException si Wompi no está configurado
     */
    public function buildWidgetFallbackUrl(Order $order): string
    {
        return $this->checkoutUrl().'?'.http_build_query($this->buildCheckoutPayload($order));
    }

    /**
     * Monto del pedido en centavos (COP * 100).
     */
    public function amountInCents(Order $order): int
    {
        return ((int) $order->total) * self::CENTS_FACTOR;
    }

    /*
    |--------------------------------------------------------------------------
    | Eventos (webhook)
    |--------------------------------------------------------------------------
    */

    /**
     * Valida el checksum del evento con el secreto de eventos.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyEventSignature(array $payload): bool
    {
        if (! $this->isEventConfigured()) {
            return false;
        }

        $signature = $payload['signature'] ?? null;
        $properties = is_array($signature) ? ($signature['properties'] ?? null) : null;
        $checksum = is_array($signature) ? ($signature['checksum'] ?? null) : null;
        $timestamp = $payload['timestamp'] ?? null;
        $data = $payload['data'] ?? null;

        if (! is_array($properties) || $properties === [] || ! is_string($checksum) || $checksum === '') {
            return false;
        }

        if (! is_numeric($timestamp) || ! is_array($data)) {
            return false;
        }

        $concatenated = '';

        foreach ($properties as $path) {
            if (! is_string($path) || $path === '') {
                return false;
            }

            $concatenated .= $this->valueAtPath($data, $path);
        }

        $expected = hash('sha256', $concatenated.((string) $timestamp).$this->eventsSecret());

        return hash_equals($expected, strtolower($checksum));
    }

    /**
     * Nombre del evento (`event`), o null si falta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function eventType(array $payload): ?string
    {
        $event = $payload['event'] ?? null;

        return is_string($event) && $event !== '' ? $event : null;
    }

    /**
     * Referencia (código de pedido) del evento, o null si falta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function eventReference(array $payload): ?string
    {
        $reference = $payload['data']['transaction']['reference'] ?? null;

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /**
     * Estado de la transacción del evento en mayúsculas, o null si falta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function eventStatus(array $payload): ?string
    {
        $status = $payload['data']['transaction']['status'] ?? null;

        return is_string($status) && $status !== '' ? strtoupper($status) : null;
    }

    /**
     * Id de la transacción del evento (`data.transaction.id`), o null si falta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function eventTransactionId(array $payload): ?string
    {
        $id = $payload['data']['transaction']['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Verifica que la transacción declare exactamente el monto y la moneda del
     * pedido: `data.transaction.amount_in_cents === order.total * 100` y
     * `data.transaction.currency === 'COP'`.
     *
     * La firma del evento solo prueba que Wompi emitió el payload; no prueba que
     * el monto cobrado corresponda a este pedido. Sin esta comparación, un
     * evento firmado con un monto manipulado aprobaría un pedido pagando menos.
     * Si el monto o la moneda faltan, no son válidos o no coinciden, devuelve
     * false y el llamador no debe tocar el estado del pedido ni el stock.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyEventAmount(Order $order, array $payload): bool
    {
        $transaction = $payload['data']['transaction'] ?? null;

        if (! is_array($transaction)) {
            return false;
        }

        $amountInCents = $this->declaredAmountInCents($transaction);
        $currency = $transaction['currency'] ?? null;

        if ($amountInCents === null || ! is_string($currency)) {
            return false;
        }

        if ($amountInCents !== $this->amountInCents($order) || $currency !== self::CURRENCY) {
            return false;
        }

        // El evento ya pasó la validación de monto y moneda: se recuerda su id
        // para que applyTransactionStatus lo persista en el pedido.
        $this->verifiedEventTransactionId = $this->eventTransactionId($payload);

        return true;
    }

    /**
     * Aplica el estado de la transacción al pedido de forma idempotente.
     *
     * Guarda `data.transaction.id` en `wompi_transaction_id` cuando el evento lo
     * trae (aprobar, rechazar o cualquier estado final): es la referencia que
     * necesita un reembolso posterior. El id ya guardado no se sobrescribe, así
     * un evento duplicado o tardío no reemplaza la transacción original.
     *
     * APPROVED pasa de pendiente_de_pago a pagado (el stock ya estaba reservado).
     * Un APPROVED que llega sobre un pedido ya cancelado se marca como pago
     * huérfano: el dinero se cobró, el pedido no revive y el admin recibe la
     * alerta para reembolsar a mano. Un APPROVED sobre un pedido ya reembolsado
     * se ignora (el dinero ya se devolvió). DECLINED/ERROR/VOIDED/EXPIRED pasa
     * de pendiente_de_pago a cancelado y restaura el stock una sola vez.
     * Cualquier otro estado o transición desde un estado ya resuelto se ignora,
     * así los eventos duplicados o fuera de orden no vuelven a descontar ni
     * restaurar stock.
     *
     * El tercer parámetro permite pasar el id de la transacción de forma
     * explícita; si se omite se usa el último recordado por `verifyEventAmount`.
     *
     * @return string 'approved' | 'orphaned' | 'cancelled' | 'ignored' | 'not_found'
     */
    public function applyTransactionStatus(Order $order, ?string $status, ?string $transactionId = null): string
    {
        $status = strtoupper((string) $status);
        $transactionId ??= $this->verifiedEventTransactionId;

        return DB::transaction(function () use ($order, $status, $transactionId): string {
            $locked = Order::whereKey($order->getKey())->lockForUpdate()->first();

            if (! $locked) {
                return 'not_found';
            }

            $this->rememberTransactionId($locked, $transactionId);

            if ($status === self::STATUS_APPROVED) {
                if ($locked->status === self::ORDER_PENDING) {
                    $locked->status = self::ORDER_PAID;
                    $locked->save();

                    return 'approved';
                }

                if ($locked->status === self::ORDER_CANCELLED) {
                    // Un pago aprobado sobre un pedido cerrado se cobró de
                    // verdad: nunca se ignora en silencio. La marca es única
                    // (el primer evento conserva la hora) y no revive el pedido
                    // ni vuelve a restaurar stock.
                    if ($locked->payment_orphaned_at === null) {
                        $locked->payment_orphaned_at = now();
                        $locked->save();

                        Log::critical('Pago Wompi aprobado sobre un pedido cancelado: requiere reembolso manual.', [
                            'order' => $locked->code,
                            'transaction_id' => $locked->wompi_transaction_id,
                            'total' => $locked->total,
                        ]);
                    }

                    return 'orphaned';
                }

                return 'ignored';
            }

            if (in_array($status, self::STATUS_CANCELLED, true)) {
                return $this->cancelLockedOrder($locked);
            }

            return 'ignored';
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Reembolsos (refund.updated)
    |--------------------------------------------------------------------------
    */

    /**
     * ¿El evento describe un reembolso?
     *
     * El nombre oficial es `refund.updated`. Además se tolera cualquier evento
     * que traiga `data.refund` y no traiga `data.transaction`: un
     * `transaction.updated` nunca se confunde con un reembolso porque siempre
     * incluye `data.transaction`.
     *
     * @param  array<string, mixed>  $payload
     */
    public function isRefundEvent(array $payload): bool
    {
        if ($this->eventType($payload) === self::EVENT_REFUND_UPDATED) {
            return true;
        }

        return ! is_array($payload['data']['transaction'] ?? null)
            && is_array($payload['data']['refund'] ?? null);
    }

    /**
     * `data.refund.transaction_id` del evento, o null si falta.
     *
     * Es el id con el que se resuelve el pedido: se compara contra
     * `orders.wompi_transaction_id`, no contra la referencia `TAG-`.
     *
     * @param  array<string, mixed>  $payload
     */
    public function refundTransactionId(array $payload): ?string
    {
        return $this->stringValue($payload['data']['refund']['transaction_id'] ?? null);
    }

    /**
     * Id del reembolso del evento: acepta `data.refund.refund_id` (contrato V2)
     * y `data.refund.id` (contrato observado en el sandbox).
     *
     * @param  array<string, mixed>  $payload
     */
    public function refundId(array $payload): ?string
    {
        $refund = $payload['data']['refund'] ?? null;
        $refund = is_array($refund) ? $refund : [];

        foreach ([$refund['refund_id'] ?? null, $refund['id'] ?? null] as $candidate) {
            $id = $this->stringValue($candidate);

            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    /**
     * `data.refund.status` en mayúsculas, o null si falta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function refundStatus(array $payload): ?string
    {
        $status = $this->stringValue($payload['data']['refund']['status'] ?? null);

        return $status === null ? null : strtoupper($status);
    }

    /**
     * Verifica que el reembolso declare exactamente el monto del pedido:
     * `data.refund.amount_in_cents === order.total * 100`.
     *
     * El evento de reembolso no trae moneda, así que no se exige. La firma del
     * evento solo prueba que Wompi emitió el payload; sin esta comparación un
     * reembolso firmado por un monto distinto al del pedido pasaría. Si el monto
     * falta o no coincide, devuelve false y el llamador no debe tocar el estado
     * del pedido ni el stock.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyRefundAmount(Order $order, array $payload): bool
    {
        $refund = $payload['data']['refund'] ?? null;

        if (! is_array($refund)) {
            return false;
        }

        $amountInCents = $this->declaredAmountInCents($refund);

        return $amountInCents !== null && $amountInCents === $this->amountInCents($order);
    }

    /**
     * Aplica el estado del reembolso al pedido de forma idempotente.
     *
     * - APPROVED: un pedido pagado pasa a `reembolsado`, se guarda
     *   `wompi_refund_id` (si viene), se marca `refund_status = approved` y se
     *   restaura el stock una sola vez bajo `lockForUpdate`. Un pago huérfano
     *   (cancelado por TTL con el pago aprobado después) también se reembolsa,
     *   pero sin restaurar stock otra vez: ya volvió al inventario al cancelar.
     *   No exige id porque la conciliación por transacción no lo conoce.
     * - PENDING: deja el pedido pagado, guarda el id si viene y mantiene
     *   `refund_status = pending`.
     * - DECLINED/ERROR/CANCELLED: deja el pedido pagado, registra
     *   `refund_status` y un motivo en `refund_error`, y permite reintentar.
     *
     * Un evento duplicado o fuera de orden de un pedido ya reembolsado,
     * cancelado o aún pendiente no restaura stock dos veces ni sobrescribe el
     * id del primer reembolso.
     *
     * @return string 'refunded' | 'pending' | 'failed' | 'ignored' | 'not_found'
     */
    public function applyRefundStatus(Order $order, ?string $status, ?string $refundId = null): string
    {
        $status = strtoupper(trim((string) $status));
        $refundId = is_string($refundId) && $refundId !== '' ? $refundId : null;

        return DB::transaction(function () use ($order, $status, $refundId): string {
            $locked = Order::whereKey($order->getKey())->lockForUpdate()->first();

            if (! $locked) {
                return 'not_found';
            }

            if ($status === self::REFUND_STATUS_APPROVED) {
                // Solo un pedido pagado o un pago huérfano se reembolsan: ya
                // reembolsado, aún pendiente de pago o cancelado sin pago
                // aprobado no mueven stock. Esta comprobación es la que hace
                // idempotente un evento duplicado.
                if ($locked->status !== self::ORDER_PAID && ! $this->isOrphanedCancelled($locked)) {
                    return 'ignored';
                }

                // Un id guardado desde la respuesta PENDING no impide aprobar:
                // el id que llega con APPROVED es el autoritativo.
                if ($refundId !== null) {
                    $locked->wompi_refund_id = $refundId;
                }

                $isOrphan = $this->isOrphanedCancelled($locked);

                $locked->status = self::ORDER_REFUNDED;
                $locked->refund_status = RefundStatus::APPROVED;
                $locked->refund_error = null;
                $locked->save();

                // El stock de un pago huérfano ya se devolvió al cancelar por
                // TTL: restaurarlo otra vez duplicaría el inventario.
                if (! $isOrphan) {
                    $this->restoreStock($locked);
                }

                return 'refunded';
            }

            if ($status === self::REFUND_STATUS_PENDING) {
                if ($locked->status !== self::ORDER_PAID && ! $this->isOrphanedCancelled($locked)) {
                    return 'ignored';
                }

                if ($refundId !== null && ! $this->hasWompiRefundId($locked)) {
                    $locked->wompi_refund_id = $refundId;
                }

                if (! RefundStatus::isPending($locked->refund_status)) {
                    $locked->refund_status = RefundStatus::PENDING;
                    $locked->refund_requested_at ??= now();
                }

                $locked->save();

                return 'pending';
            }

            if (in_array($status, [
                self::REFUND_STATUS_DECLINED,
                self::REFUND_STATUS_ERROR,
                self::REFUND_STATUS_CANCELLED,
            ], true)) {
                if (($locked->status !== self::ORDER_PAID && ! $this->isOrphanedCancelled($locked))
                    || RefundStatus::isApproved($locked->refund_status)) {
                    return 'ignored';
                }

                $locked->refund_status = strtolower($status);
                $locked->refund_error = 'Wompi reportó el reembolso como '.$status.'.';
                $locked->save();

                return 'failed';
            }

            return 'ignored';
        });
    }

    /**
     * Solicita un reembolso total a Wompi.
     *
     * Envía el contrato observado (legacy) y los campos V2 en el mismo payload:
     * el sandbox ignora los V2 y responde 201 con `data.id`, mientras que la doc
     * vigente describe 202 con `refund_id`. El parser acepta ambos.
     *
     * No lanza excepciones de negocio: el llamador decide qué hacer con el
     * resultado. Un fallo de red devuelve un resultado ambiguo (no sabemos si
     * Wompi alcanzó a crear el reembolso).
     */
    public function requestRefund(Order $order, string $idempotencyKey, ?string $reason = null): WompiRefundResult
    {
        if ($this->privateKey() === '') {
            return WompiRefundResult::configurationFailure();
        }

        try {
            $response = Http::withToken($this->privateKey())
                ->timeout(self::REFUND_TIMEOUT_SECONDS)
                ->acceptJson()
                ->post($this->refundUrl(), $this->refundPayload($order, $idempotencyKey, $reason));
        } catch (ConnectionException) {
            return WompiRefundResult::networkFailure();
        }

        return $this->refundResult($response);
    }

    /** Consulta el estado actual de un reembolso por su id. */
    public function fetchRefund(string $refundId): WompiRefundResult
    {
        if ($this->privateKey() === '') {
            return WompiRefundResult::configurationFailure();
        }

        try {
            $response = Http::withToken($this->privateKey())
                ->timeout(self::REFUND_TIMEOUT_SECONDS)
                ->acceptJson()
                ->get($this->refundUrl().'/'.rawurlencode($refundId));
        } catch (ConnectionException) {
            return WompiRefundResult::networkFailure();
        }

        return $this->refundResult($response);
    }

    /**
     * Último reembolso registrado en la transacción, o null si no hay.
     *
     * Wompi no incluye el id del reembolso en `data.refunds`, así que este
     * resultado sirve para conciliar el estado, no para guardar el id.
     */
    public function refundFromTransaction(string $transactionId): ?WompiRefundResult
    {
        if ($this->privateKey() === '') {
            return null;
        }

        try {
            $response = Http::withToken($this->privateKey())
                ->timeout(self::REFUND_TIMEOUT_SECONDS)
                ->acceptJson()
                ->get($this->apiUrl().'/transactions/'.rawurlencode($transactionId));
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $refunds = $response->json('data.refunds');

        if (! is_array($refunds) || $refunds === []) {
            return null;
        }

        $refund = end($refunds);

        if (! is_array($refund)) {
            return null;
        }

        return new WompiRefundResult(
            accepted: true,
            httpStatus: $response->status(),
            id: null,
            status: $this->normalizeRefundStatus($refund['status'] ?? null),
            errorMessage: $this->stringValue($refund['status_message'] ?? null),
        );
    }

    /**
     * Payload híbrido: campos legacy que el sandbox entiende y campos V2 que la
     * documentación vigente exige. `test_scenario` solo viaja al sandbox.
     *
     * @return array<string, mixed>
     */
    private function refundPayload(Order $order, string $idempotencyKey, ?string $reason): array
    {
        $amountInCents = ((int) $order->total) * self::CENTS_FACTOR;
        $reason = is_string($reason) && trim($reason) !== ''
            ? trim($reason)
            : 'Reembolso solicitado desde el panel administrativo';

        $payload = [
            'transaction_id' => (string) $order->wompi_transaction_id,
            'amount_in_cents' => $amountInCents,
            'reason' => $reason,
            'reference' => (string) $order->code,
        ];

        $merchantId = $this->stringValue(config('services.wompi.merchant_id'));

        if ($merchantId !== null) {
            // Las comisiones no vienen en el objeto de la transacción. El
            // sandbox acepta cero y calcula el total con ese valor; si producción
            // exige la comisión real, se ajusta aquí sin cambiar el flujo.
            $feeInCents = 0;
            $feeVatInCents = 0;

            $payload += [
                'idempotency_key' => $idempotencyKey,
                'merchant_id' => $merchantId,
                'region' => (string) (config('services.wompi.region') ?: 'CO'),
                'currency' => self::CURRENCY,
                'fee_in_cents' => $feeInCents,
                'fee_vat_in_cents' => $feeVatInCents,
                'total_freeze_amount' => $amountInCents + $feeInCents + $feeVatInCents,
                'refund_type' => 'TOTAL',
                'original_amount_in_cents' => $amountInCents,
                'references' => [mb_substr((string) $order->code, 0, 40)],
            ];
        }

        $scenario = $this->refundTestScenario();

        if ($scenario !== null) {
            $payload['test_scenario'] = $scenario;
        }

        return $payload;
    }

    /** Normaliza una respuesta de reembolso (legacy o V2) a un DTO. */
    private function refundResult(Response $response): WompiRefundResult
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        [$errorCode, $errorMessage] = $this->refundError($json);

        return new WompiRefundResult(
            // Un 409 de idempotencia devuelve el reembolso ya existente.
            accepted: $response->successful() || $response->status() === 409,
            httpStatus: $response->status(),
            id: $this->refundIdFromResponse($json),
            status: $this->refundStatusFromResponse($json),
            errorCode: $errorCode,
            errorMessage: $errorMessage,
        );
    }

    private function refundIdFromResponse(array $json): ?string
    {
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $refund = is_array($data['refund'] ?? null) ? $data['refund'] : [];

        foreach ([
            $json['refund_id'] ?? null,
            $data['refund_id'] ?? null,
            $refund['refund_id'] ?? null,
            $refund['id'] ?? null,
            $data['id'] ?? null,
        ] as $candidate) {
            $id = $this->stringValue($candidate);

            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    private function refundStatusFromResponse(array $json): ?string
    {
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $refund = is_array($data['refund'] ?? null) ? $data['refund'] : [];

        foreach ([
            $json['status'] ?? null,
            $data['status'] ?? null,
            $refund['status'] ?? null,
        ] as $candidate) {
            $status = $this->normalizeRefundStatus($candidate);

            if ($status !== null) {
                return $status;
            }
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function refundError(array $json): array
    {
        $error = is_array($json['error'] ?? null) ? $json['error'] : [];
        $message = $this->stringValue($error['message'] ?? null);

        if ($message === null && is_array($error['messages'] ?? null)) {
            foreach ($error['messages'] as $value) {
                $first = is_array($value) ? reset($value) : $value;
                $message = $this->stringValue($first);

                if ($message !== null) {
                    break;
                }
            }
        }

        return [$this->stringValue($error['type'] ?? null), $message];
    }

    private function normalizeRefundStatus(mixed $value): ?string
    {
        $status = $this->stringValue($value);

        return $status !== null ? strtoupper($status) : null;
    }

    /**
     * Guarda el id de la transacción en el pedido bloqueado, sin sobrescribir el
     * que ya estaba registrado.
     */
    private function rememberTransactionId(Order $locked, ?string $transactionId): void
    {
        if ($transactionId === null || $transactionId === '') {
            return;
        }

        if ($locked->wompi_transaction_id === $transactionId) {
            return;
        }

        if (is_string($locked->wompi_transaction_id) && $locked->wompi_transaction_id !== '') {
            return;
        }

        $locked->wompi_transaction_id = $transactionId;
        $locked->save();
    }

    /**
     * Cancela un pedido pendiente y devuelve su stock al inventario una sola vez.
     *
     * Es la misma operación segura que usa el webhook cuando Wompi rechaza el
     * pago (DECLINED/ERROR/VOIDED/EXPIRED), pero invocable sin evento: la usa el
     * cierre de pedidos vencidos cuando el webhook nunca llega. Toma el bloqueo
     * de escritura del pedido dentro de una transacción, así dos llamadores
     * concurrentes (webhook y comando) no restauran el stock dos veces: el
     * segundo ve el estado ya resuelto y no hace nada.
     *
     * @return string 'cancelled' | 'ignored' | 'not_found'
     */
    public function cancelPendingOrder(Order $order): string
    {
        return DB::transaction(function () use ($order): string {
            $locked = Order::whereKey($order->getKey())->lockForUpdate()->first();

            if (! $locked) {
                return 'not_found';
            }

            return $this->cancelLockedOrder($locked);
        });
    }

    /**
     * Cancela un pedido que ya tiene el bloqueo de escritura tomado.
     *
     * Solo un pedido en `pendiente_de_pago` se cancela y restaura stock; un
     * pedido ya cancelado, pagado o en cualquier otro estado se ignora. Los
     * items sin producto asociado se saltan sin romper el lote.
     *
     * @return string 'cancelled' | 'ignored'
     */
    private function cancelLockedOrder(Order $locked): string
    {
        if ($locked->status !== self::ORDER_PENDING) {
            return 'ignored';
        }

        $this->restoreStock($locked);

        $locked->status = self::ORDER_CANCELLED;
        $locked->save();

        return 'cancelled';
    }

    /**
     * Devuelve al inventario el stock de cada item del pedido bloqueado, una sola
     * vez. Los items sin producto asociado se saltan sin romper el lote.
     */
    private function restoreStock(Order $locked): void
    {
        foreach ($locked->items()->get() as $item) {
            $product = Product::whereKey($item->product_id)->lockForUpdate()->first();

            if ($product) {
                $product->increment('stock', (int) $item->quantity);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Cierre de pedidos pendientes
    |--------------------------------------------------------------------------
    */

    /**
     * Minutos que se espera el pago de un pedido Wompi antes de cerrarlo.
     *
     * Se configura con `services.wompi.pending_ttl_minutes`
     * (WOMPI_PENDING_TTL_MINUTES). Un valor no numérico o menor que 1 se trata
     * como ausente y cae al default, para que una variable de entorno mal escrita
     * no cierre pedidos recién creados.
     */
    public function pendingTtlMinutes(): int
    {
        $configured = config(self::PENDING_TTL_CONFIG);
        $minutes = is_numeric($configured) ? (int) $configured : 0;

        return $minutes >= 1 ? $minutes : self::PENDING_TTL_DEFAULT_MINUTES;
    }

    /**
     * Cierra los pedidos Wompi que llevan más de la TTL en `pendiente_de_pago`.
     *
     * Solo considera `payment_method = wompi` con `status = pendiente_de_pago` y
     * `created_at` igual o anterior al umbral: la contraentrega y cualquier pedido
     * ya pagado, cancelado o en un estado posterior quedan fuera. Cada pedido se
     * cierra con `expirePendingOrder`, que consulta Wompi cuando hay transaction
     * id, bloquea la fila y restaura el stock una sola vez, así que repetir la
     * ejecución no duplica stock. Los pedidos sin items (o con items cuyo
     * producto ya no existe) se cierran sin romper el lote.
     *
     * @return int número de pedidos cerrados en esta pasada
     */
    public function expirePendingOrders(): int
    {
        $threshold = now()->subMinutes($this->pendingTtlMinutes());
        $expired = 0;

        Order::query()
            ->where('payment_method', CheckoutService::WOMPI_PAYMENT_METHOD)
            ->where('status', self::ORDER_PENDING)
            ->where('created_at', '<=', $threshold)
            ->orderBy('id')
            ->chunkById(100, function ($orders) use (&$expired): void {
                foreach ($orders as $order) {
                    if ($this->expirePendingOrder($order)) {
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    /**
     * Cierra un pedido vencido solo cuando hay certeza de que no se pagó.
     *
     * Si el pedido guardó un transaction id, se consulta el estado real en
     * Wompi: APPROVED aplica el pago (el pedido no se cancela), PENDING o un
     * fallo final permiten cancelar, y un error de consulta o un estado
     * desconocido dejan el pedido pendiente para el siguiente ciclo. Cancelar a
     * ciegas podría convertir un pago aprobado en un huérfano evitable.
     */
    private function expirePendingOrder(Order $order): bool
    {
        $transactionId = $order->wompi_transaction_id;

        if (is_string($transactionId) && $transactionId !== '') {
            $status = $this->transactionStatus($transactionId);

            if ($status === null) {
                return false;
            }

            if ($status === self::STATUS_APPROVED) {
                $this->applyTransactionStatus($order, self::STATUS_APPROVED, $transactionId);

                return false;
            }

            if ($status !== 'PENDING' && ! in_array($status, self::STATUS_CANCELLED, true)) {
                return false;
            }
        }

        return $this->cancelPendingOrder($order) === 'cancelled';
    }

    /**
     * Estado real de una transacción en Wompi, o null si no se pudo consultar.
     *
     * La API de pagos solo permite consultar por transaction id (no por
     * referencia), así que esto aplica a pedidos que ya guardaron el id desde un
     * evento previo. Un fallo de red, una respuesta no exitosa o un payload sin
     * estado devuelven null: el llamador no debe cancelar sin certeza.
     */
    public function transactionStatus(string $transactionId): ?string
    {
        if ($this->privateKey() === '') {
            return null;
        }

        try {
            $response = Http::withToken($this->privateKey())
                ->timeout(self::TRANSACTION_TIMEOUT_SECONDS)
                ->acceptJson()
                ->get($this->apiUrl().'/transactions/'.rawurlencode($transactionId));
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $status = $response->json('data.status');

        return is_string($status) && $status !== '' ? strtoupper($status) : null;
    }

    /**
     * Monto en centavos declarado por un evento (transacción o reembolso), o null
     * si falta o no es un entero (los montos manipulados o de tipo inesperado se
     * rechazan).
     *
     * @param  array<string, mixed>  $event
     */
    private function declaredAmountInCents(array $event): ?int
    {
        $amount = $event['amount_in_cents'] ?? null;

        if (is_int($amount)) {
            return $amount;
        }

        if (is_string($amount) && ctype_digit($amount)) {
            return (int) $amount;
        }

        return null;
    }

    private function hasWompiRefundId(Order $order): bool
    {
        return is_string($order->wompi_refund_id) && $order->wompi_refund_id !== '';
    }

    /**
     * ¿Es un pedido cancelado por TTL cuyo pago Wompi se aprobó después?
     */
    private function isOrphanedCancelled(Order $order): bool
    {
        return $order->status === self::ORDER_CANCELLED && $order->payment_orphaned_at !== null;
    }

    /**
     * Normaliza un valor escalar del payload (string o entero) a string no
     * vacío, o null si falta o no es utilizable.
     */
    private function stringValue(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Resuelve un path con puntos ("transaction.status") dentro del payload.
     */
    private function valueAtPath(array $data, string $path): string
    {
        $current = $data;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return '';
            }

            $current = $current[$segment];
        }

        if (is_bool($current)) {
            return $current ? 'true' : 'false';
        }

        if (is_int($current) || is_float($current)) {
            return (string) $current;
        }

        return is_string($current) ? $current : '';
    }

    private function apiUrl(): string
    {
        return rtrim((string) (config('services.wompi.api_url') ?? 'https://sandbox.wompi.co/v1'), '/');
    }

    private function refundUrl(): string
    {
        return $this->apiUrl().'/refunds';
    }

    private function privateKey(): string
    {
        return (string) (config('services.wompi.private_key') ?? '');
    }

    /**
     * Escenario de pruebas de Wompi (`test_scenario`). Solo viaja al sandbox:
     * en producción se omite aunque la variable exista.
     */
    private function refundTestScenario(): ?string
    {
        if (! str_contains($this->apiUrl(), 'sandbox')) {
            return null;
        }

        return $this->stringValue(config('services.wompi.refund_test_scenario'));
    }

    private function publicKey(): string
    {
        return (string) (config('services.wompi.public_key') ?? '');
    }

    private function integritySecret(): string
    {
        return (string) (config('services.wompi.integrity_secret') ?? '');
    }

    private function eventsSecret(): string
    {
        return (string) (config('services.wompi.events_secret') ?? '');
    }
}
