<?php

namespace Tests\Feature;

use App\Livewire\Checkout\CheckoutForm;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Services\CartService;
use App\Services\CheckoutService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Idempotencia del checkout (P2-05).
 *
 * Un intento de checkout lleva un token de sesión; el pedido lo guarda con un
 * índice único. Dos confirmaciones del mismo intento (doble clic, peticiones
 * concurrentes) crean un solo pedido y descuentan stock una sola vez. El token
 * rota tras el éxito, así que un intento posterior es un checkout nuevo y un
 * replay secuencial sobre el carrito vacío se rechaza.
 */
#[Group('critical')]
#[Group('checkout')]
class CheckoutIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = Category::create(['name' => 'Caballero', 'slug' => 'caballero']);
    }

    private function product(int $stock = 5): Product
    {
        $this->sequence++;

        return Product::create([
            'category_id' => $this->category->id,
            'name' => "Reloj {$this->sequence}",
            'slug' => "reloj-{$this->sequence}",
            'precio' => 200000,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }

    /** @return array{nombre: string, email: string, telefono: string, direccion: string, ciudad: string} */
    private function shipping(): array
    {
        return [
            'nombre' => 'Ana Pérez',
            'email' => 'ana@example.com',
            'telefono' => '3001234567',
            'direccion' => 'Calle 10 # 20-30',
            'ciudad' => 'Bogotá',
        ];
    }

    /**
     * Confirma un checkout con el token indicado, reponiendo el carrito para
     * simular un segundo envío del mismo intento.
     */
    private function confirmWithToken(Product $product, string $token, int $quantity = 2): Order
    {
        app(CartService::class)->addToSession($product->id, $quantity);

        return app(CheckoutService::class)->confirm($this->shipping(), null, true, true, $token);
    }

    private function makeOrder(string $token): Order
    {
        return Order::create([
            'code' => 'TAG-'.Str::upper(Str::random(8)),
            'status' => CheckoutService::STATUS,
            'total' => 430000,
            'shipping_cost' => 30000,
            'payment_method' => CheckoutService::PAYMENT_METHOD,
            'shipping_address' => ['nombre' => 'Ana Pérez'],
            'checkout_token' => $token,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Mismo intento, una sola orden
    |--------------------------------------------------------------------------
    */

    public function test_dos_confirmaciones_con_el_mismo_token_crean_un_solo_pedido_y_descuentan_stock_una_vez(): void
    {
        $product = $this->product(5);
        $token = (string) Str::uuid();

        $first = $this->confirmWithToken($product, $token);
        $second = $this->confirmWithToken($product, $token);

        $this->assertSame($first->id, $second->id, 'El segundo envío devuelve el pedido ya creado');
        $this->assertSame(1, Order::count(), 'Un intento crea exactamente un pedido');
        $this->assertSame(3, $product->fresh()->stock, 'El stock se descuenta una sola vez');
        $this->assertFalse($second->wasRecentlyCreated, 'El duplicado no crea un pedido nuevo');
        $this->assertSame($token, (string) $first->fresh()->checkout_token, 'El pedido guarda el token del intento');
    }

    public function test_el_token_de_checkout_es_unico_en_la_base_de_datos(): void
    {
        $this->assertTrue(
            Schema::hasColumn('orders', 'checkout_token'),
            'orders debe tener la columna checkout_token',
        );

        $token = (string) Str::uuid();
        $this->makeOrder($token);

        $this->expectException(QueryException::class);
        $this->makeOrder($token);
    }

    public function test_tokens_distintos_crean_pedidos_distintos(): void
    {
        $product = $this->product(5);

        $first = $this->confirmWithToken($product, (string) Str::uuid());
        $second = $this->confirmWithToken($product, (string) Str::uuid());

        $this->assertNotSame($first->id, $second->id, 'Dos intentos distintos son dos compras distintas');
        $this->assertSame(2, Order::count());
        $this->assertSame(1, $product->fresh()->stock);
    }

    public function test_un_token_invalido_se_rechaza_sin_crear_pedido(): void
    {
        $product = $this->product(5);

        app(CartService::class)->addToSession($product->id, 2);

        try {
            app(CheckoutService::class)->confirm($this->shipping(), null, true, true, 'no-es-un-uuid');
            $this->fail('Se esperaba RuntimeException para un token inválido.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('intento', strtolower($e->getMessage()));
        }

        $this->assertSame(0, Order::count(), 'Un token inválido no crea pedido');
        $this->assertSame(5, $product->fresh()->stock, 'Un token inválido no descuenta stock');
    }

    /*
    |--------------------------------------------------------------------------
    | Componente Livewire: token de sesión, rotación y botón
    |--------------------------------------------------------------------------
    */

    public function test_el_intento_rota_su_token_de_sesion_tras_el_exito(): void
    {
        $product = $this->product(5);
        app(CartService::class)->addToSession($product->id, 2);

        $component = Livewire::test(CheckoutForm::class);

        $token = session('checkout.attempt');
        $this->assertTrue(
            is_string($token) && Str::isUuid($token),
            'El intento debe tener un token UUID en sesión desde el montaje',
        );

        $component
            ->set('acceptTerms', true)
            ->set('acceptPrivacy', true)
            ->set('nombre', 'Ana Pérez')
            ->set('email', 'ana@example.com')
            ->set('telefono', '3001234567')
            ->set('direccion', 'Calle 10 # 20-30')
            ->set('ciudad', 'Bogotá')
            ->call('confirm')
            ->assertHasNoErrors();

        $order = Order::sole();

        $this->assertSame($token, (string) $order->checkout_token, 'El pedido guarda el token del intento');
        $this->assertSame(3, $product->fresh()->stock);

        $rotated = session('checkout.attempt');
        $this->assertTrue(is_string($rotated) && Str::isUuid($rotated), 'Tras el éxito hay un token nuevo');
        $this->assertNotSame($token, $rotated, 'El token del intento consumido no se reutiliza');
    }

    public function test_doble_clic_secuencial_no_duplica_el_pedido(): void
    {
        $product = $this->product(5);
        app(CartService::class)->addToSession($product->id, 2);

        $component = Livewire::test(CheckoutForm::class)
            ->set('acceptTerms', true)
            ->set('acceptPrivacy', true)
            ->set('nombre', 'Ana Pérez')
            ->set('email', 'ana@example.com')
            ->set('telefono', '3001234567')
            ->set('direccion', 'Calle 10 # 20-30')
            ->set('ciudad', 'Bogotá')
            ->call('confirm')
            ->assertHasNoErrors();

        $this->assertSame(1, Order::count());
        $this->assertSame(3, $product->fresh()->stock);

        $component->call('confirm')->assertHasErrors('cart');

        $this->assertSame(1, Order::count(), 'El segundo clic no crea otro pedido');
        $this->assertSame(3, $product->fresh()->stock, 'El segundo clic no descuenta stock');
    }

    public function test_el_boton_de_confirmar_se_deshabilita_mientras_procesa(): void
    {
        $product = $this->product(5);
        app(CartService::class)->addToSession($product->id, 1);

        Livewire::test(CheckoutForm::class)
            ->assertSeeHtml('wire:loading.attr="disabled"');
    }
}
