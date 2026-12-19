<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderCancellationService;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Regresión independiente de S5 (P2-09): transición con lock de fila.
 *
 * Cubre el camino real de cancelación con restock, la invariante de filas y
 * stock ante rechazos, el flujo completo, las reglas de reembolso y abono
 * evaluadas sobre la fila bloqueada, el SQL FOR UPDATE y el PATCH del admin.
 */
#[Group('critical')]
class OrderStatusTransitionLockVerifierRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Category::create(['name' => 'Caballero', 'slug' => 'caballero']);
    }

    private function product(array $overrides = []): Product
    {
        $this->sequence++;

        return Product::create(array_merge([
            'category_id' => $this->category->id,
            'name' => "Reloj {$this->sequence}",
            'slug' => "reloj-{$this->sequence}",
            'precio' => 200000,
            'stock' => 5,
            'is_active' => true,
        ], $overrides));
    }

    private function order(array $overrides = []): Order
    {
        $this->sequence++;

        return Order::create(array_merge([
            'code' => 'TAG-'.Str::upper(Str::random(8)),
            'user_id' => null,
            'status' => 'pendiente_de_pago',
            'total' => 430000,
            'shipping_cost' => 0,
            'payment_method' => 'contraentrega',
            'shipping_address' => [
                'nombre' => 'Ana Pérez',
                'email' => 'ana@example.com',
                'telefono' => '3001234567',
                'direccion' => 'Calle 10 # 20-30',
                'ciudad' => 'Bogotá',
            ],
        ], $overrides));
    }

    private function orderHash(int $id): string
    {
        return hash('sha256', json_encode((array) DB::table('orders')->where('id', $id)->first()));
    }

    private function productHash(int $id): string
    {
        return hash('sha256', json_encode((array) DB::table('products')->where('id', $id)->first()));
    }

    private function assertThrowsRuntime(callable $fn, string $expectedMessage): void
    {
        try {
            $fn();
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }

    public function test_modelo_obsoleto_con_fila_cancelada_por_el_servicio_real(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order();
        $order->items()->create(['product_id' => $product->id, 'quantity' => 2, 'price' => 200000]);
        $product->decrement('stock', 2);
        $this->assertSame(3, $product->fresh()->stock);

        $stale = Order::findOrFail($order->id);
        $this->assertSame('pendiente_de_pago', (string) $stale->status);

        app(OrderCancellationService::class)->cancel($order);
        $this->assertSame('cancelado', (string) $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);

        $orderHashBefore = $this->orderHash($order->id);
        $productHashBefore = $this->productHash($product->id);

        $this->assertThrowsRuntime(
            fn () => app(OrderStatusService::class)->transition($stale, 'pagado'),
            'Transición de estado inválida: no se puede pasar de «cancelado» a «pagado».'
        );

        $this->assertSame('cancelado', (string) $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertSame($orderHashBefore, $this->orderHash($order->id), 'order row byte-identical after rejection');
        $this->assertSame($productHashBefore, $this->productHash($product->id), 'product row byte-identical after rejection');
    }

    public function test_caminos_de_error_conservan_las_filas_y_el_stock(): void
    {
        // Already advanced in DB while stale model says pendiente.
        $order = $this->order();
        $stale = Order::findOrFail($order->id);
        $order->update(['status' => 'pagado']);
        $hashBefore = $this->orderHash($order->id);

        $this->assertThrowsRuntime(
            fn () => app(OrderStatusService::class)->transition($stale, 'pagado'),
            'Transición de estado inválida: no se puede pasar de «pagado» a «pagado».'
        );
        $this->assertSame('pagado', (string) $order->fresh()->status);
        $this->assertSame($hashBefore, $this->orderHash($order->id));

        // Invalid jump on a fresh model.
        $fresh = Order::findOrFail($order->id);
        $this->assertThrowsRuntime(
            fn () => app(OrderStatusService::class)->transition($fresh, 'entregado'),
            'Transición de estado inválida: no se puede pasar de «pagado» a «entregado».'
        );
        $this->assertSame($hashBefore, $this->orderHash($order->id));

        // Terminal entregado rejects further transitions; reembolsado/cancelado have no exits.
        $order->update(['status' => 'entregado']);
        $hashTerminal = $this->orderHash($order->id);
        $this->assertThrowsRuntime(
            fn () => app(OrderStatusService::class)->transition(Order::findOrFail($order->id), 'pagado'),
            'Transición de estado inválida: no se puede pasar de «entregado» a «pagado».'
        );
        $this->assertSame($hashTerminal, $this->orderHash($order->id));
    }

    public function test_flujo_normal_completo_refresca_el_modelo(): void
    {
        $order = $this->order();
        $service = app(OrderStatusService::class);

        $service->transition($order, 'pagado');
        $this->assertSame('pagado', (string) $order->status);
        $service->transition($order, 'en_preparacion');
        $this->assertSame('en_preparacion', (string) $order->status);
        $service->transition($order, 'enviado');
        $this->assertSame('enviado', (string) $order->status);
        $service->transition($order, 'entregado');
        $this->assertSame('entregado', (string) $order->status);
        $this->assertSame('entregado', (string) $order->fresh()->status);
    }

    public function test_reembolso_pendiente_bloquea_y_lee_la_fila_bloqueada(): void
    {
        // Stale model says no refund in progress, DB row says pending.
        $order = $this->order(['status' => 'pagado']);
        $stale = Order::findOrFail($order->id);
        $this->assertNull($stale->refund_status);
        $order->update(['refund_status' => 'pending']);
        $hashBefore = $this->orderHash($order->id);

        foreach (['en_preparacion', 'enviado', 'entregado'] as $to) {
            $this->assertThrowsRuntime(
                fn () => app(OrderStatusService::class)->transition(clone $stale, $to),
                'El pedido tiene un reembolso en curso; no se puede avanzar hasta que Wompi lo confirme.'
            );
        }
        $this->assertSame('pagado', (string) $order->fresh()->status);
        $this->assertSame('pending', (string) $order->fresh()->refund_status);
        $this->assertSame($hashBefore, $this->orderHash($order->id));

        // Stale model says pending, DB row says refund failed (not pending): locked row wins.
        $stalePending = Order::findOrFail($order->id); // refund_status pending in memory
        $this->assertSame('pending', (string) $stalePending->refund_status);
        $order->update(['refund_status' => 'declined', 'refund_error' => 'rechazado']);
        app(OrderStatusService::class)->transition($stalePending, 'en_preparacion');
        $this->assertSame('en_preparacion', (string) $order->fresh()->status);
        $this->assertSame('en_preparacion', (string) $stalePending->status);
    }

    public function test_regla_de_abono_usa_la_fila_bloqueada(): void
    {
        $order = $this->order(['shipping_cost' => 30000]);
        $stale = Order::findOrFail($order->id);
        $hashBefore = $this->orderHash($order->id);

        $this->assertThrowsRuntime(
            fn () => app(OrderStatusService::class)->transition($stale, 'pagado'),
            'El pedido contraentrega requiere confirmar el abono de envío antes de avanzar.'
        );
        $this->assertSame('pendiente_de_pago', (string) $order->fresh()->status);
        $this->assertSame($hashBefore, $this->orderHash($order->id));

        // Advance confirmed in DB while stale model still has null.
        $order->update(['advance_confirmed_at' => now()]);
        $this->assertNull($stale->advance_confirmed_at);
        app(OrderStatusService::class)->transition($stale, 'pagado');
        $this->assertSame('pagado', (string) $order->fresh()->status);
        $this->assertSame('pagado', (string) $stale->status);
        $this->assertNotNull($stale->advance_confirmed_at);

        // Free-shipping contraentrega has no advance to confirm.
        $free = $this->order(['shipping_cost' => 0]);
        app(OrderStatusService::class)->transition($free, 'pagado');
        $this->assertSame('pagado', (string) $free->fresh()->status);
    }

    public function test_la_transicion_emite_for_update(): void
    {
        $order = $this->order();
        $service = app(OrderStatusService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->transition($order, 'pagado');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $sqls = array_map(fn ($q) => $q['query'], $queries);
        $lockQuery = null;
        $updateIndex = null;
        foreach ($sqls as $i => $sql) {
            if (preg_match('/from\s+"orders".*for update/i', $sql)) {
                $lockQuery = $i;
            }
            if (preg_match('/^update\s+"orders"/i', $sql)) {
                $updateIndex = $i;
            }
        }
        $this->assertNotNull($lockQuery, 'Expected SELECT ... FOR UPDATE on orders. Queries: '.json_encode($sqls));
        $this->assertNotNull($updateIndex, 'Expected UPDATE on orders. Queries: '.json_encode($sqls));
        $this->assertLessThan($updateIndex, $lockQuery, 'Lock select must run before update');
        $this->assertSame('pagado', (string) $order->fresh()->status);
    }

    public function test_patch_del_admin_con_transiciones_validas_e_invalidas(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $empleado = User::factory()->create(['role' => 'empleado']);
        $order = $this->order();

        // Valid transition via admin PATCH.
        $this->actingAs($admin)
            ->patch(route('admin.orders.status', $order), ['status' => 'pagado'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHas('success', 'Estado del pedido actualizado.');
        $this->assertSame('pagado', (string) $order->fresh()->status);

        // Invalid transition via admin PATCH -> errors, row unchanged.
        $hashBefore = $this->orderHash($order->id);
        $this->actingAs($admin)
            ->patch(route('admin.orders.status', $order), ['status' => 'pendiente_de_pago'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHasErrors(['status' => 'Transición de estado inválida: no se puede pasar de «pagado» a «pendiente_de_pago».']);
        $this->assertSame('pagado', (string) $order->fresh()->status);
        $this->assertSame($hashBefore, $this->orderHash($order->id));

        // Advance-pending contraentrega: admin PATCH to pagado rejected until confirmAdvance.
        $pending = $this->order(['shipping_cost' => 30000]);
        $this->actingAs($admin)
            ->patch(route('admin.orders.status', $pending), ['status' => 'pagado'])
            ->assertRedirect(route('admin.orders.show', $pending))
            ->assertSessionHasErrors(['status' => 'El pedido contraentrega requiere confirmar el abono de envío antes de avanzar.']);
        $this->assertSame('pendiente_de_pago', (string) $pending->fresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.orders.advance', $pending))
            ->assertRedirect(route('admin.orders.show', $pending))
            ->assertSessionHas('success', 'Abono de envío confirmado. El pedido puede avanzar a pagado.');

        $this->actingAs($empleado)
            ->patch(route('admin.orders.status', $pending), ['status' => 'pagado'])
            ->assertRedirect(route('admin.orders.show', $pending))
            ->assertSessionHas('success', 'Estado del pedido actualizado.');
        $this->assertSame('pagado', (string) $pending->fresh()->status);

        // Cliente cannot access admin status route.
        $cliente = User::factory()->create(['role' => 'cliente']);
        $this->actingAs($cliente)
            ->patch(route('admin.orders.status', $pending), ['status' => 'en_preparacion'])
            ->assertForbidden();
        $this->assertSame('pagado', (string) $pending->fresh()->status);

        // Unknown status value rejected by validation, row unchanged.
        $this->actingAs($admin)
            ->patch(route('admin.orders.status', $pending), ['status' => 'inventado'])
            ->assertSessionHasErrors('status');
        $this->assertSame('pagado', (string) $pending->fresh()->status);
    }
}
