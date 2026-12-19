<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderCancellationService;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Transiciones de estado con lock de fila (P2-09).
 *
 * `OrderStatusService::transition` no puede confiar en el estado que trae el
 * modelo en memoria: entre la lectura que hizo el panel y el guardado, una
 * cancelación o un webhook pueden haber cambiado la fila. La transición
 * bloquea la fila, revalida el estado actual en la base y solo entonces
 * guarda; un modelo obsoleto recibe error en vez de revivir el pedido.
 */
class OrderStatusTransitionLockTest extends TestCase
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

    public function test_modelo_obsoleto_no_revive_un_pedido_cancelado_ni_duplica_stock(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order();
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 200000,
        ]);
        $product->decrement('stock', 2);

        // El panel cargó el pedido cuando estaba pendiente_de_pago.
        $stale = Order::findOrFail($order->id);
        $this->assertSame('pendiente_de_pago', (string) $stale->status);

        // Otra petición lo cancela y restaura el stock antes de que el panel guarde.
        app(OrderCancellationService::class)->cancel($order);
        $this->assertSame('cancelado', (string) $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);

        try {
            app(OrderStatusService::class)->transition($stale, 'pagado');
            $this->fail('Un modelo obsoleto no puede revivir un pedido cancelado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cancelado', $e->getMessage());
        }

        $this->assertSame('cancelado', (string) $order->fresh()->status, 'El pedido sigue cancelado');
        $this->assertSame(5, $product->fresh()->stock, 'El stock no se descuenta dos veces');
    }

    public function test_modelo_obsoleto_no_repite_una_transicion_ya_aplicada(): void
    {
        $order = $this->order();
        $stale = Order::findOrFail($order->id);

        // Otra petición ya lo pasó a pagado.
        $order->update(['status' => 'pagado']);

        try {
            app(OrderStatusService::class)->transition($stale, 'pagado');
            $this->fail('Repetir la transición sobre un estado ya aplicado debe fallar.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Transición de estado inválida', $e->getMessage());
        }

        $this->assertSame('pagado', (string) $order->fresh()->status);
    }

    public function test_transicion_valida_actualiza_modelo_y_base(): void
    {
        $order = $this->order();
        $service = app(OrderStatusService::class);

        $service->transition($order, 'pagado');
        $this->assertSame('pagado', (string) $order->status, 'El modelo del llamador refleja el nuevo estado');
        $this->assertSame('pagado', (string) $order->fresh()->status);

        $service->transition($order, 'en_preparacion');
        $this->assertSame('en_preparacion', (string) $order->fresh()->status);
    }

    public function test_la_exigencia_de_abono_sigue_vigente(): void
    {
        $order = $this->order(['shipping_cost' => 30000]);
        $service = app(OrderStatusService::class);

        try {
            $service->transition($order, 'pagado');
            $this->fail('Sin abono confirmado no debe avanzar a pagado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('abono de envío', $e->getMessage());
        }

        $this->assertSame('pendiente_de_pago', (string) $order->fresh()->status);

        $order->update(['advance_confirmed_at' => now()]);
        $fresh = Order::findOrFail($order->id);

        $service->transition($fresh, 'pagado');
        $this->assertSame('pagado', (string) $fresh->fresh()->status);
    }

    public function test_el_admin_sigue_pudiendo_avanzar_el_pedido(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $order = $this->order();

        $this->actingAs($admin)
            ->patch(route('admin.orders.status', $order), ['status' => 'pagado'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHas('success', 'Estado del pedido actualizado.');

        $this->assertSame('pagado', (string) $order->fresh()->status);
    }
}
