<?php

namespace Tests\Feature;

use App\Mail\OrderStatusMail;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\WompiService;
use App\Support\RefundStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * S3 (P1-03): un pago aprobado que llega después del cierre por TTL.
 *
 * Antes de expirar un pedido Wompi con transaction id, el cierre consulta el
 * estado real de la transacción: solo cancela si Wompi confirma que sigue
 * pendiente (o falló), aplica el pago si ya está aprobada y no toca el pedido
 * si la consulta no da certeza.
 *
 * Un APPROVED que aun así llega sobre un pedido cancelado se marca como pago
 * huérfano (`payment_orphaned_at`), alerta con `Log::critical` y queda
 * disponible para reembolso manual del admin; nunca se ignora en silencio y
 * nunca se reembolsa solo. Al reembolsar un huérfano el stock no se restaura
 * otra vez: ya volvió al inventario al cancelar.
 */
#[Group('critical')]
#[Group('stock')]
class PaymentOrphanRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const PRIVATE_KEY = 'prv_test_fake_private_key';

    private const EVENTS_SECRET = 'test_events_fake_secret';

    private const API_URL = 'https://sandbox.wompi.co/v1';

    private const REFUND_URL = 'https://sandbox.wompi.co/v1/refunds';

    private Category $category;

    private User $admin;

    private User $empleado;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Tiempo congelado: la TTL se mide en minutos.
        $this->travelTo(Carbon::parse('2026-01-01 12:00:00'));

        $this->category = Category::create(['name' => 'Caballero', 'slug' => 'caballero']);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->empleado = User::factory()->create(['role' => 'empleado']);

        config()->set('services.wompi.private_key', self::PRIVATE_KEY);
        config()->set('services.wompi.events_secret', self::EVENTS_SECRET);
        config()->set('services.wompi.api_url', self::API_URL);
    }

    private function product(array $overrides = []): Product
    {
        $this->sequence++;

        return Product::create(array_merge([
            'category_id' => $this->category->id,
            'name' => "Reloj {$this->sequence}",
            'slug' => "reloj-{$this->sequence}",
            'precio' => 1290000,
            'stock' => 5,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * Pedido tal como queda tras el checkout: stock ya descontado y
     * `created_at` retrasado `$minutesAgo` minutos.
     */
    private function order(
        Product $product,
        array $overrides = [],
        int $quantity = 1,
        int $minutesAgo = 0,
    ): Order {
        $product->decrement('stock', $quantity);

        $order = Order::create(array_merge([
            'code' => 'TAG-'.Str::upper(Str::random(8)),
            'user_id' => null,
            'status' => 'pendiente_de_pago',
            'total' => (int) $product->precio * $quantity,
            'shipping_cost' => 0,
            'payment_method' => CheckoutService::WOMPI_PAYMENT_METHOD,
            'shipping_address' => ['nombre' => 'Ana Pérez', 'email' => 'ana@example.com'],
        ], $overrides));

        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => $quantity,
            'price' => (int) $product->precio,
        ]);

        if ($minutesAgo > 0) {
            DB::table('orders')
                ->where('id', $order->id)
                ->update(['created_at' => now()->subMinutes($minutesAgo)]);

            $order->refresh();
        }

        return $order;
    }

    /**
     * Pedido ya cerrado por TTL: cancelado y con el stock devuelto.
     */
    private function cancelledOrder(Product $product, int $quantity = 1): Order
    {
        $order = $this->order($product, [], $quantity, minutesAgo: 45);

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 1')
            ->assertSuccessful();

        return $order->refresh();
    }

    /**
     * Payload `transaction.updated` firmado localmente, mismo contrato que usa
     * el webhook real.
     */
    private function eventPayload(array $transaction, ?string $secret = null): array
    {
        $timestamp = 1700000000;
        $secret ??= self::EVENTS_SECRET;
        $properties = ['transaction.id', 'transaction.status', 'transaction.amount_in_cents'];
        $data = ['transaction' => $transaction];
        $concatenated = '';

        foreach ($properties as $path) {
            $concatenated .= $this->valueAtPath($data, $path);
        }

        return [
            'event' => 'transaction.updated',
            'data' => $data,
            'environment' => 'test',
            'signature' => [
                'properties' => $properties,
                'checksum' => hash('sha256', $concatenated.$timestamp.$secret),
            ],
            'timestamp' => $timestamp,
            'sent_at' => '2026-01-01T00:00:00.000Z',
        ];
    }

    private function transactionFor(Order $order, string $status, array $overrides = []): array
    {
        return array_merge([
            'id' => 'txn_'.Str::random(12),
            'status' => $status,
            'reference' => $order->code,
            'amount_in_cents' => ((int) $order->total) * 100,
            'currency' => 'COP',
        ], $overrides);
    }

    private function valueAtPath(array $data, string $path): string
    {
        $current = $data;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return '';
            }

            $current = $current[$segment];
        }

        return is_scalar($current) ? (string) $current : '';
    }

    private function fakeTransaction(string $transactionId, string $status): void
    {
        Http::fake([
            self::API_URL.'/transactions/'.$transactionId => Http::response([
                'data' => ['id' => $transactionId, 'status' => $status],
            ], 200),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Consulta previa al cierre por TTL
    |--------------------------------------------------------------------------
    */

    public function test_si_wompi_ya_aprobo_la_transaccion_el_cierre_aplica_el_pago_y_no_cancela(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, ['wompi_transaction_id' => 'txn_t3_aprobada'], quantity: 2, minutesAgo: 45);

        $this->fakeTransaction('txn_t3_aprobada', 'APPROVED');

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 0')
            ->assertSuccessful();

        $order->refresh();
        $this->assertSame('pagado', $order->status, 'La transacción aprobada se aplica en vez de cancelar');
        $this->assertSame(3, $product->fresh()->stock, 'El stock reservado no se devuelve');

        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && $request->url() === self::API_URL.'/transactions/txn_t3_aprobada'
            && $request->hasHeader('Authorization', 'Bearer '.self::PRIVATE_KEY));
    }

    public function test_si_wompi_sigue_pendiente_el_cierre_cancela_y_restaura_stock(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, ['wompi_transaction_id' => 'txn_t3_pendiente'], quantity: 2, minutesAgo: 45);

        $this->fakeTransaction('txn_t3_pendiente', 'PENDING');

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 1')
            ->assertSuccessful();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_si_wompi_reporta_la_transaccion_rechazada_el_cierre_cancela(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, ['wompi_transaction_id' => 'txn_t3_rechazada'], quantity: 2, minutesAgo: 45);

        $this->fakeTransaction('txn_t3_rechazada', 'DECLINED');

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 1')
            ->assertSuccessful();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_si_la_consulta_a_wompi_falla_el_cierre_no_cancela_ni_restaura(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, ['wompi_transaction_id' => 'txn_t3_error'], quantity: 2, minutesAgo: 45);

        Http::fake([
            '*' => Http::response(['error' => 'boom'], 500),
        ]);

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pendiente_de_pago', $order->fresh()->status, 'Sin certeza no se cancela');
        $this->assertSame(3, $product->fresh()->stock, 'Sin cancelación no hay restock');
    }

    public function test_si_la_consulta_a_wompi_no_tiene_conexion_el_cierre_no_cancela(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, ['wompi_transaction_id' => 'txn_t3_timeout'], quantity: 2, minutesAgo: 45);

        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pendiente_de_pago', $order->fresh()->status);
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_si_wompi_devuelve_un_estado_desconocido_el_cierre_no_cancela(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, ['wompi_transaction_id' => 'txn_t3_raro'], quantity: 2, minutesAgo: 45);

        $this->fakeTransaction('txn_t3_raro', 'SOMETHING_NEW');

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pendiente_de_pago', $order->fresh()->status);
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_sin_transaction_id_el_cierre_cancela_sin_llamar_a_wompi(): void
    {
        Http::fake();

        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, [], quantity: 2, minutesAgo: 45);

        $this->artisan('orders:expire-wompi-pending')
            ->expectsOutputToContain('Pedidos Wompi pendientes expirados: 1')
            ->assertSuccessful();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);
        Http::assertNothingSent();
    }

    /*
    |--------------------------------------------------------------------------
    | Pago huérfano: APPROVED después del cierre
    |--------------------------------------------------------------------------
    */

    public function test_webhook_aprobado_sobre_un_pedido_cancelado_marca_pago_huerfano_y_alerta(): void
    {
        Log::spy();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product, quantity: 2);

        $transaction = $this->transactionFor($order, 'APPROVED', ['id' => 'txn_t3_huerfana']);

        $this->postJson(route('webhooks.wompi'), $this->eventPayload($transaction))
            ->assertOk()
            ->assertJson(['result' => 'orphaned']);

        $order->refresh();
        $this->assertSame('cancelado', $order->status, 'El pago tardío no revive el pedido');
        $this->assertNotNull($order->payment_orphaned_at);
        $this->assertSame('txn_t3_huerfana', $order->wompi_transaction_id);
        $this->assertSame(5, $product->fresh()->stock, 'El cierre ya había restaurado el stock');

        Log::shouldHaveReceived('critical')->once();
    }

    public function test_webhook_aprobado_duplicado_no_repite_la_alerta_ni_cambia_la_marca(): void
    {
        Log::spy();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product, quantity: 2);

        $transaction = $this->transactionFor($order, 'APPROVED', ['id' => 'txn_t3_duplicada']);
        $payload = $this->eventPayload($transaction);

        $this->postJson(route('webhooks.wompi'), $payload)
            ->assertOk()
            ->assertJson(['result' => 'orphaned']);

        $firstMark = $order->fresh()->payment_orphaned_at;

        $this->travel(5)->minutes();

        $this->postJson(route('webhooks.wompi'), $payload)
            ->assertOk()
            ->assertJson(['result' => 'orphaned']);

        $this->assertTrue($firstMark->equalTo($order->fresh()->payment_orphaned_at), 'La primera marca se conserva');
        $this->assertSame(5, $product->fresh()->stock);
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_webhook_aprobado_sobre_un_pedido_ya_reembolsado_se_ignora(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, [
            'status' => 'reembolsado',
            'wompi_transaction_id' => 'txn_t3_reembolsada',
            'refund_status' => RefundStatus::APPROVED,
        ]);

        $transaction = $this->transactionFor($order, 'APPROVED', ['id' => 'txn_t3_reembolsada']);

        $this->postJson(route('webhooks.wompi'), $this->eventPayload($transaction))
            ->assertOk()
            ->assertJson(['result' => 'ignored']);

        $order->refresh();
        $this->assertNull($order->payment_orphaned_at);
        $this->assertSame('reembolsado', $order->status);
        $this->assertSame(4, $product->fresh()->stock, 'No se toca el stock de un pedido ya reembolsado');
    }

    /*
    |--------------------------------------------------------------------------
    | Reembolso manual del pago huérfano
    |--------------------------------------------------------------------------
    */

    public function test_admin_reembolsa_un_pago_huerfano_sin_restaurar_stock_otra_vez(): void
    {
        Mail::fake();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product, quantity: 2);
        $order->forceFill([
            'wompi_transaction_id' => 'txn_t3_reembolso',
            'payment_orphaned_at' => now(),
        ])->save();

        Http::fake([
            self::REFUND_URL => Http::response([
                'data' => ['id' => 'refund_huerfano_123', 'status' => 'APPROVED'],
            ], 200),
        ]);

        $this->actingAs($this->admin)
            ->from(route('admin.orders.show', $order))
            ->post(route('admin.orders.refund', $order))
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('reembolsado', $order->status);
        $this->assertSame(RefundStatus::APPROVED, $order->refund_status);
        $this->assertSame('refund_huerfano_123', $order->wompi_refund_id);
        $this->assertSame(5, $product->fresh()->stock, 'El stock ya se había restaurado al cancelar: no se duplica');
        Mail::assertSent(OrderStatusMail::class);
    }

    public function test_la_alerta_de_pago_huerfano_desaparece_del_detalle_tras_el_reembolso_aprobado(): void
    {
        Mail::fake();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product, quantity: 2);
        $order->forceFill([
            'wompi_transaction_id' => 'txn_t3_alerta_detalle',
            'payment_orphaned_at' => now(),
        ])->save();

        Http::fake([
            self::REFUND_URL => Http::response([
                'data' => ['id' => 'refund_alerta_detalle', 'status' => 'APPROVED'],
            ], 200),
        ]);

        $before = $this->actingAs($this->admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Requiere reembolso', $before);

        $this->actingAs($this->admin)->post(route('admin.orders.refund', $order));
        $this->assertSame('reembolsado', $order->fresh()->status);

        $after = $this->actingAs($this->admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('Requiere reembolso', $after, 'El detalle no debe pedir un reembolso ya aprobado');
        $this->assertStringNotContainsString('Pago huérfano', $after);
    }

    public function test_el_listado_deja_de_marcar_el_pago_huerfano_tras_el_reembolso_aprobado(): void
    {
        Mail::fake();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product, quantity: 2);
        $order->forceFill([
            'wompi_transaction_id' => 'txn_t3_alerta_listado',
            'payment_orphaned_at' => now(),
        ])->save();

        Http::fake([
            self::REFUND_URL => Http::response([
                'data' => ['id' => 'refund_alerta_listado', 'status' => 'APPROVED'],
            ], 200),
        ]);

        $before = $this->actingAs($this->admin)
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Pago huérfano', $before);

        $this->actingAs($this->admin)->post(route('admin.orders.refund', $order));
        $this->assertSame('reembolsado', $order->fresh()->status);

        $after = $this->actingAs($this->admin)
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('Pago huérfano', $after, 'El listado no debe seguir marcando un pago ya reembolsado');
    }

    public function test_empleado_no_puede_reembolsar_un_pago_huerfano(): void
    {
        Http::fake();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product);
        $order->forceFill([
            'wompi_transaction_id' => 'txn_t3_empleado',
            'payment_orphaned_at' => now(),
        ])->save();

        $this->actingAs($this->empleado)
            ->post(route('admin.orders.refund', $order))
            ->assertForbidden();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertNull($order->fresh()->refund_status);
        Http::assertNothingSent();
    }

    public function test_un_pedido_cancelado_sin_pago_huerfano_no_se_puede_reembolsar(): void
    {
        Http::fake();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product);

        $this->actingAs($this->admin)
            ->from(route('admin.orders.show', $order))
            ->post(route('admin.orders.refund', $order))
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors('order');

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertNull($order->fresh()->refund_status);
        Http::assertNothingSent();
    }

    public function test_el_admin_ve_la_alerta_y_el_boton_de_reembolso_del_pago_huerfano(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product);
        $order->forceFill([
            'wompi_transaction_id' => 'txn_t3_alerta',
            'payment_orphaned_at' => now(),
        ])->save();

        $this->actingAs($this->admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('Pago huérfano')
            ->assertSee('txn_t3_alerta')
            ->assertSee('Reembolsar con Wompi');
    }

    public function test_conciliacion_retoma_un_reembolso_pendiente_de_un_pago_huerfano(): void
    {
        Mail::fake();

        $product = $this->product(['stock' => 5]);
        $order = $this->cancelledOrder($product, quantity: 2);
        $order->forceFill([
            'wompi_transaction_id' => 'txn_t3_conciliar',
            'payment_orphaned_at' => now()->subMinutes(30),
            'refund_status' => RefundStatus::PENDING,
            'refund_requested_at' => now()->subMinutes(10),
            'refund_idempotency_key' => 'key-huerfano',
        ])->save();

        Http::fake([
            self::REFUND_URL => Http::response([
                'data' => ['id' => 'refund_huerfano_conciliado', 'status' => 'APPROVED'],
            ], 200),
        ]);

        $this->artisan('orders:reconcile-refunds')->assertSuccessful();

        $order->refresh();
        $this->assertSame('reembolsado', $order->status);
        $this->assertSame(RefundStatus::APPROVED, $order->refund_status);
        $this->assertSame(5, $product->fresh()->stock, 'La conciliación tampoco duplica el restock');
    }
}
