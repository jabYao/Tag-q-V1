<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Services\CheckoutService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Cierre de pedidos contraentrega abandonados: `orders:expire-contraentrega-pending`
 * cancela los que llevan más de 48 h en `pendiente_de_pago` sin abono confirmado
 * y libera el stock reservado.
 *
 * Solo toca `payment_method = contraentrega` + `status = pendiente_de_pago` +
 * abono de envío pendiente (`shipping_cost > 0`) + `advance_confirmed_at IS
 * NULL`: Wompi, los pedidos con abono confirmado, los de envío gratis (sin
 * abono que confirmar) y los estados posteriores quedan intactos. La
 * cancelación usa el mismo servicio transaccional que el panel, así que repetir
 * la ejecución no duplica stock.
 */
#[Group('critical')]
#[Group('stock')]
class ExpireContraentregaOrdersTest extends TestCase
{
    use RefreshDatabase;

    /** TTL aprobada por el dueño: 48 horas. */
    private const TTL_MINUTES = 48 * 60;

    private Category $category;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Tiempo congelado: la TTL se mide en horas y así los umbrales no
        // dependen del reloj real ni de las fronteras de minuto.
        $this->travelTo(Carbon::parse('2026-01-01 12:00:00'));

        $this->category = Category::create(['name' => 'Caballero', 'slug' => 'caballero']);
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
     * Pedido tal como queda tras el checkout: el stock ya está reservado
     * (descontado) y `created_at` se retrasa `$minutesAgo` minutos para simular
     * el tiempo que lleva esperando el abono.
     *
     * `$shippingCost` > 0 modela un pedido con abono de envío pendiente; 0 es un
     * pedido con envío gratis, que no tiene abono que confirmar.
     */
    private function order(
        Product $product,
        int $quantity = 1,
        int $minutesAgo = 0,
        string $status = 'pendiente_de_pago',
        string $paymentMethod = CheckoutService::PAYMENT_METHOD,
        bool $advanceConfirmed = false,
        int $shippingCost = 30000,
    ): Order {
        $product->decrement('stock', $quantity);

        $order = $this->newOrder($status, $paymentMethod, $advanceConfirmed, $shippingCost);

        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => $quantity,
            'price' => (int) $product->precio,
        ]);

        $this->age($order, $minutesAgo);

        return $order;
    }

    /**
     * Pedido sin items: el caso que antes dejaría el lote a medias.
     */
    private function orderWithoutItems(int $minutesAgo): Order
    {
        $order = $this->newOrder('pendiente_de_pago', CheckoutService::PAYMENT_METHOD, false, 30000);

        $this->age($order, $minutesAgo);

        return $order;
    }

    private function newOrder(
        string $status,
        string $paymentMethod,
        bool $advanceConfirmed,
        int $shippingCost = 30000,
    ): Order {
        return Order::create([
            'code' => 'TAG-'.Str::upper(Str::random(8)),
            'status' => $status,
            'total' => 1290000,
            'shipping_cost' => $shippingCost,
            'payment_method' => $paymentMethod,
            'shipping_address' => ['nombre' => 'Ana Pérez'],
            'advance_confirmed_at' => $advanceConfirmed ? now() : null,
        ]);
    }

    private function age(Order $order, int $minutesAgo): void
    {
        if ($minutesAgo <= 0) {
            return;
        }

        DB::table('orders')
            ->where('id', $order->id)
            ->update(['created_at' => now()->subMinutes($minutesAgo)]);

        $order->refresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Cierre del pedido vencido
    |--------------------------------------------------------------------------
    */

    public function test_pedido_contraentrega_vencido_sin_abono_se_cancela_y_restaura_stock(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, quantity: 2, minutesAgo: self::TTL_MINUTES + 60);

        $this->assertSame(3, $product->fresh()->stock, 'El checkout ya reservó el stock');

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 1')
            ->assertSuccessful();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock, 'El stock reservado vuelve al inventario');
    }

    public function test_pedido_contraentrega_justo_en_el_limite_de_48_horas_se_cancela(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, quantity: 2, minutesAgo: self::TTL_MINUTES);

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 1')
            ->assertSuccessful();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_pedido_contraentrega_reciente_permanece_pendiente_sin_restaurar_stock(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, quantity: 2, minutesAgo: self::TTL_MINUTES - 1);

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pendiente_de_pago', $order->fresh()->status, 'Todavía está dentro de la TTL');
        $this->assertSame(3, $product->fresh()->stock, 'El stock sigue reservado para el abono en curso');
    }

    /*
    |--------------------------------------------------------------------------
    | TRIANGULATE: nada fuera de contraentrega + pendiente + sin abono
    |--------------------------------------------------------------------------
    */

    public function test_pedido_con_abono_confirmado_no_se_cancela(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order(
            $product,
            quantity: 2,
            minutesAgo: self::TTL_MINUTES + 60,
            advanceConfirmed: true,
        );

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pendiente_de_pago', $order->fresh()->status, 'El abono confirmado protege el pedido');
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_pedido_con_envio_gratis_no_se_cancela(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order(
            $product,
            quantity: 2,
            minutesAgo: self::TTL_MINUTES + 60,
            shippingCost: 0,
        );

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pendiente_de_pago', $order->fresh()->status, 'Sin abono que confirmar no hay abandono por medir');
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_pedido_wompi_antiguo_queda_intacto(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order(
            $product,
            quantity: 2,
            minutesAgo: self::TTL_MINUTES + 60,
            paymentMethod: CheckoutService::WOMPI_PAYMENT_METHOD,
        );

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pendiente_de_pago', $order->fresh()->status, 'Wompi tiene su propia TTL');
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_pedido_pagado_antiguo_queda_intacto(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order(
            $product,
            quantity: 2,
            minutesAgo: self::TTL_MINUTES + 60,
            status: 'pagado',
        );

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('pagado', $order->fresh()->status);
        $this->assertSame(3, $product->fresh()->stock, 'Un pedido pagado conserva el stock reservado');
    }

    public function test_ejecucion_repetida_no_duplica_el_stock(): void
    {
        $product = $this->product(['stock' => 5]);
        $order = $this->order($product, quantity: 2, minutesAgo: self::TTL_MINUTES + 60);

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 1')
            ->assertSuccessful();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 0')
            ->assertSuccessful();

        $this->assertSame('cancelado', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock, 'La segunda pasada no vuelve a restaurar el stock');
    }

    public function test_lote_con_pedido_sin_items_se_procesa_completo(): void
    {
        $empty = $this->orderWithoutItems(minutesAgo: self::TTL_MINUTES + 60);

        $product = $this->product(['stock' => 5]);
        $healthy = $this->order($product, quantity: 2, minutesAgo: self::TTL_MINUTES + 30);

        $this->artisan('orders:expire-contraentrega-pending')
            ->expectsOutputToContain('Pedidos contraentrega pendientes expirados: 2')
            ->assertSuccessful();

        $this->assertSame('cancelado', $empty->fresh()->status);
        $this->assertSame('cancelado', $healthy->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock, 'El pedido posterior al irregular sí restaura stock');
    }

    public function test_el_comando_esta_programado_cada_hora(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) ($event->command ?? ''), 'orders:expire-contraentrega-pending'));

        $this->assertCount(1, $events, 'El comando debe estar programado exactamente una vez');

        $this->assertSame('0 * * * *', $events->first()->expression, 'La TTL de 48 h se revisa cada hora');
    }
}
