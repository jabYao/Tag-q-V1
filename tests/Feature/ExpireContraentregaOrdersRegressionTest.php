<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\OrderCancellationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Regresión independiente de S1 (P2-04): TTL 48 h de contraentrega.
 *
 * Complementa ExpireContraentregaOrdersTest con el camino real del checkout,
 * el borde exacto de 48 h, el lote de más de 100 pedidos, la inmutabilidad de
 * los pedidos protegidos y el mutex del schedule.
 */
#[Group('critical')]
#[Group('stock')]
class ExpireContraentregaOrdersRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-03-01 10:00:00'));
        $this->category = Category::create(['name' => 'Caballero', 'slug' => 'caballero']);
    }

    /**
     * Precio por debajo del umbral de envío gratis: el checkout cobra el abono
     * de envío y el pedido entra en la cohorte del TTL.
     */
    private function product(int $stock = 5, int $price = 200000): Product
    {
        $this->seq++;

        return Product::create([
            'category_id' => $this->category->id,
            'name' => "Reloj {$this->seq}",
            'slug' => "reloj-{$this->seq}",
            'precio' => $price,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }

    /** Pedido con stock ya reservado y created_at retrasado, como tras el checkout. */
    private function makeOrder(array $attrs = [], array $items = []): Order
    {
        $order = Order::create(array_merge([
            'code' => 'TAG-'.Str::upper(Str::random(8)),
            'status' => 'pendiente_de_pago',
            'total' => 430000,
            'shipping_cost' => 30000,
            'payment_method' => CheckoutService::PAYMENT_METHOD,
            'shipping_address' => ['nombre' => 'Ana'],
            'advance_confirmed_at' => null,
        ], $attrs));

        foreach ($items as [$product, $qty]) {
            $product->decrement('stock', $qty);
            $order->items()->create([
                'product_id' => $product->id,
                'quantity' => $qty,
                'price' => (int) $product->precio,
            ]);
        }

        if (isset($attrs['created_at'])) {
            DB::table('orders')->where('id', $order->id)->update(['created_at' => $attrs['created_at']]);
            $order->refresh();
        }

        return $order;
    }

    /** @return array{0: int, 1: string} */
    private function expire(): array
    {
        $code = Artisan::call('orders:expire-contraentrega-pending');

        return [$code, Artisan::output()];
    }

    public function test_camino_real_del_checkout_a_las_49h_se_cancela_y_restaura_stock(): void
    {
        $product = $this->product(5);
        app(CartService::class)->addToSession($product->id, 2);

        $order = app(CheckoutService::class)->confirm(
            ['nombre' => 'Ana', 'email' => 'ana@example.com', 'telefono' => '3001234567', 'direccion' => 'Calle 1', 'ciudad' => 'Bogotá'],
            null,
            true,
            true,
        );

        $this->assertSame('contraentrega', (string) $order->payment_method);
        $this->assertSame(30000, (int) $order->shipping_cost, 'El checkout cobró el abono de envío');
        $this->assertSame(3, $product->fresh()->stock);

        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subHours(49)]);
        $order->refresh();

        [$code, $output] = $this->expire();

        $this->assertSame(0, $code);
        $this->assertSame("Pedidos contraentrega pendientes expirados: 1 (TTL 48 horas).\n", $output);
        $this->assertSame('cancelado', (string) $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_borde_de_48h_se_cancela_y_47h59_sigue_intacto(): void
    {
        $atLimit = $this->product(5);
        $expired = $this->makeOrder(['created_at' => now()->subMinutes(48 * 60)], [[$atLimit, 2]]);
        $inside = $this->product(5);
        $recent = $this->makeOrder(['created_at' => now()->subMinutes(48 * 60 - 1)], [[$inside, 2]]);

        [$code, $output] = $this->expire();

        $this->assertSame(0, $code);
        $this->assertSame("Pedidos contraentrega pendientes expirados: 1 (TTL 48 horas).\n", $output);
        $this->assertSame('cancelado', (string) $expired->fresh()->status);
        $this->assertSame(5, $atLimit->fresh()->stock);
        $this->assertSame('pendiente_de_pago', (string) $recent->fresh()->status);
        $this->assertSame(3, $inside->fresh()->stock);
    }

    public function test_pedidos_protegidos_quedan_byte_identicos(): void
    {
        $advance = $this->makeOrder(
            ['created_at' => now()->subHours(60), 'advance_confirmed_at' => now()->subHours(50)],
            [[$this->product(5), 1]],
        );
        $wompi = $this->makeOrder(
            ['created_at' => now()->subHours(60), 'payment_method' => CheckoutService::WOMPI_PAYMENT_METHOD],
            [[$this->product(5), 1]],
        );
        $paid = $this->makeOrder(['created_at' => now()->subHours(60), 'status' => 'pagado'], [[$this->product(5), 1]]);
        $shipped = $this->makeOrder(['created_at' => now()->subHours(60), 'status' => 'enviado'], [[$this->product(5), 1]]);
        $recent = $this->makeOrder(['created_at' => now()->subHours(47)], [[$this->product(5), 1]]);
        $freeShipping = $this->makeOrder(
            ['created_at' => now()->subHours(60), 'shipping_cost' => 0],
            [[$this->product(5), 1]],
        );

        $ids = [$advance->id, $wompi->id, $paid->id, $shipped->id, $recent->id, $freeShipping->id];
        $before = DB::table('orders')->whereIn('id', $ids)->orderBy('id')->get()->toArray();

        [$code, $output] = $this->expire();

        $this->assertSame(0, $code);
        $this->assertSame("Pedidos contraentrega pendientes expirados: 0 (TTL 48 horas).\n", $output);
        $this->assertEquals($before, DB::table('orders')->whereIn('id', $ids)->orderBy('id')->get()->toArray());
    }

    public function test_repetir_el_comando_y_cancelar_despues_no_duplica_stock(): void
    {
        $product = $this->product(5);
        $order = $this->makeOrder(['created_at' => now()->subHours(49)], [[$product, 2]]);

        [$firstCode, $first] = $this->expire();
        [$secondCode, $second] = $this->expire();

        $this->assertSame(0, $firstCode);
        $this->assertSame(0, $secondCode);
        $this->assertSame("Pedidos contraentrega pendientes expirados: 1 (TTL 48 horas).\n", $first);
        $this->assertSame("Pedidos contraentrega pendientes expirados: 0 (TTL 48 horas).\n", $second);
        $this->assertSame(5, $product->fresh()->stock);

        try {
            app(OrderCancellationService::class)->cancel($order->fresh());
            $this->fail('Se esperaba RuntimeException al cancelar un pedido ya cancelado.');
        } catch (\RuntimeException $e) {
            $this->assertSame('El pedido ya está cancelado.', $e->getMessage());
        }

        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_lote_de_mas_de_100_pedidos_se_procesa_completo(): void
    {
        $product = $this->product(200);
        $ids = [];

        for ($i = 0; $i < 120; $i++) {
            $ids[] = $this->makeOrder(['created_at' => now()->subHours(49 + ($i % 5))], [[$product, 1]])->id;
        }

        $this->assertSame(80, $product->fresh()->stock);

        [$code, $output] = $this->expire();

        $this->assertSame(0, $code);
        $this->assertSame("Pedidos contraentrega pendientes expirados: 120 (TTL 48 horas).\n", $output);
        $this->assertSame(120, DB::table('orders')->whereIn('id', $ids)->where('status', 'cancelado')->count());
        $this->assertSame(200, $product->fresh()->stock);
    }

    public function test_el_comando_esta_programado_cada_hora_sin_solaparse(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) ($event->command ?? ''), 'orders:expire-contraentrega-pending'));

        $this->assertCount(1, $events, 'El comando debe estar programado exactamente una vez.');
        $this->assertSame('0 * * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping, 'Debe usar withoutOverlapping.');
    }
}
