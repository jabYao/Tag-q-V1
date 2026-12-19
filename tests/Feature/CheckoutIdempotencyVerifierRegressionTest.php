<?php

namespace Tests\Feature;

use App\Livewire\Checkout\CheckoutForm;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Services\CartService;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Regresión independiente de S2 (P2-05): caminos que el test del autor no
 * cubre directamente.
 *
 * 1. La violación real del índice único (SQLSTATE 23505) devuelve el pedido
 *    ganador y revierte por completo la transacción perdedora (stock y carrito).
 * 2. Un duplicado del mismo intento no reenvía el correo de pedido creado.
 * 3. El botón declara `wire:loading.attr="disabled"` y `wire:target="confirm"`.
 */
#[Group('critical')]
#[Group('checkout')]
class CheckoutIdempotencyVerifierRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'verifier-cat'],
            ['name' => 'Verifier'],
        );

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Reloj',
            'slug' => 'reloj-'.Str::random(6),
            'precio' => 200000,
            'stock' => 5,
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

    public function test_la_violacion_23505_devuelve_el_pedido_ganador_y_revierte_la_perdedora(): void
    {
        config()->set('database.connections.pgsql_winner', config('database.connections.pgsql'));

        $product = $this->product();
        $token = (string) Str::uuid();
        app(CartService::class)->addToSession($product->id, 2);

        $winnerId = null;
        $fired = false;

        // Simula la petición ganadora que confirma entre el chequeo previo y el
        // insert de esta petición: el índice único decide y esta debe devolver
        // el pedido ganador sin tocar stock ni carrito.
        Order::creating(function (Order $order) use (&$fired, &$winnerId, $token): void {
            if ($fired || $order->checkout_token !== $token) {
                return;
            }

            $fired = true;
            $winnerId = DB::connection('pgsql_winner')->table('orders')->insertGetId([
                'code' => 'TAG-W'.Str::upper(Str::random(6)),
                'checkout_token' => $token,
                'user_id' => null,
                'status' => CheckoutService::STATUS,
                'total' => 430000,
                'shipping_cost' => 30000,
                'payment_method' => CheckoutService::PAYMENT_METHOD,
                'shipping_address' => json_encode(['nombre' => 'Winner']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $result = app(CheckoutService::class)->confirm($this->shipping(), null, true, true, $token);

            $this->assertTrue($fired, 'La petición ganadora se simuló durante el insert');
            $this->assertSame($winnerId, $result->id, 'La perdedora devuelve el pedido ganador');
            $this->assertFalse($result->wasRecentlyCreated);
            $this->assertSame(1, Order::count());
            $this->assertSame(5, $product->fresh()->stock, 'La transacción perdedora revierte el descuento');
            $this->assertSame(
                [['product_id' => $product->id, 'quantity' => 2]],
                app(CartService::class)->getSessionCart(),
                'La transacción perdedora no limpia el carrito',
            );
        } finally {
            Order::flushEventListeners();

            if ($winnerId !== null) {
                DB::connection('pgsql_winner')->table('orders')->where('id', $winnerId)->delete();
            }

            DB::purge('pgsql_winner');
            config()->set('database.connections.pgsql_winner', null);
        }
    }

    public function test_un_duplicado_no_reenvia_el_correo_y_el_replay_sobre_carrito_vacio_se_rechaza(): void
    {
        Mail::fake();

        $product = $this->product();
        app(CartService::class)->addToSession($product->id, 2);

        $component = Livewire::test(CheckoutForm::class);
        $original = session('checkout.attempt');

        $this->assertTrue(is_string($original) && Str::isUuid($original));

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

        $this->assertSame($original, (string) $order->checkout_token);
        $this->assertSame(3, $product->fresh()->stock);
        Mail::assertSentCount(1);

        $component->call('confirm')->assertHasErrors('cart');
        $this->assertSame('Tu carrito está vacío.', $component->errors()->first('cart'));

        // Replay con el token viejo y el carrito repuesto: devuelve el pedido
        // existente sin crear otro ni reenviar el correo.
        session(['checkout.attempt' => $original]);
        app(CartService::class)->addToSession($product->id, 2);

        $component->call('confirm')->assertHasNoErrors();

        $this->assertSame(1, Order::count());
        $this->assertSame(3, $product->fresh()->stock);
        $this->assertNotSame($original, session('checkout.attempt'), 'El token se rota otra vez');
        Mail::assertSentCount(1);
    }

    public function test_el_boton_deshabilitado_apunta_a_la_accion_confirm(): void
    {
        $product = $this->product();
        app(CartService::class)->addToSession($product->id, 1);

        $html = Livewire::test(CheckoutForm::class)->html();

        $this->assertMatchesRegularExpression('/<form[^>]*wire:submit="confirm"/', $html);
        $this->assertMatchesRegularExpression(
            '/<button[^>]*type="submit"[^>]*wire:loading\.attr="disabled"[^>]*wire:target="confirm"[^>]*>/',
            $html,
        );
    }
}
