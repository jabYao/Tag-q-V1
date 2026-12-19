<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Support\CloudinaryUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Imágenes de las tres categorías de la home (P2-29).
 *
 * La URL de «Niños» respondía 404 porque estaba fijada en la vista. Las tres
 * imágenes viven ahora en `config/storefront.php` (`category_images`) y la
 * home las lee de ahí, con un asset vigente para «Niños». La suite no hace
 * peticiones HTTP a terceros: la validez del ID es inventario versionado.
 */
class StorefrontCategoryImagesTest extends TestCase
{
    use RefreshDatabase;

    private const BROKEN_NINOS_URL = 'https://res.cloudinary.com/dg6iut6sl/image/upload/v1791664129/1pc_Boys_Girls_Fashion_Cartoon_Football_Dinosaur_Kids_Watch_Round_LED_Digital_Wristband_Clock_Affordable_Back_To_School_Watch_Suitable_For_Students_Fashion_School_Supplies_Electronic_Watch_Suitable_For_Daily_Life_School_Party_Travel_Friend_kq7mec.jpg';

    public function test_la_config_declara_exactamente_las_tres_categorias_con_urls_https_de_cloudinary(): void
    {
        $images = config('storefront.category_images');

        $this->assertIsArray($images, 'config/storefront.php debe declarar category_images');
        $this->assertSame(
            ['caballero', 'dama', 'ninos'],
            array_keys($images),
            'La config declara exactamente caballero, dama y ninos',
        );

        foreach ($images as $slug => $url) {
            $this->assertIsString($url, "La imagen de {$slug} debe ser una URL string");
            $this->assertNotSame('', trim($url), "La imagen de {$slug} no puede estar vacía");
            $this->assertStringStartsWith(
                'https://res.cloudinary.com/dg6iut6sl/image/upload/',
                $url,
                "La imagen de {$slug} debe ser una URL HTTPS de Cloudinary",
            );

            $parts = parse_url($url);
            $this->assertSame('https', $parts['scheme'] ?? null);
            $this->assertSame('res.cloudinary.com', $parts['host'] ?? null);
            $this->assertStringNotContainsString(self::BROKEN_NINOS_URL, $url);
            $this->assertStringNotContainsString('kq7mec', $url, 'La URL rota no puede volver a la config');
        }

        $this->assertStringContainsString(
            'tag-q/producto/demo/pink-dial.jpg',
            $images['ninos'],
            '«Niños» usa el asset vigente de Loto Kids Rosa',
        );
    }

    public function test_la_home_renderiza_las_tres_imagenes_de_categoria_desde_la_config(): void
    {
        foreach (['caballero', 'dama', 'ninos'] as $slug) {
            Category::create(['name' => ucfirst($slug), 'slug' => $slug]);
        }

        Http::fake();

        $html = $this->get('/')->assertOk()->getContent();

        foreach (config('storefront.category_images') as $slug => $url) {
            $this->assertStringContainsString(
                e(CloudinaryUrl::webp($url)),
                $html,
                "La home debe renderizar la imagen configurada de {$slug}",
            );
        }

        $this->assertStringNotContainsString('kq7mec', $html, 'La home no debe contener la URL rota de «Niños»');
        Http::assertNothingSent();
    }

    public function test_la_imagen_vigente_de_ninos_se_renderiza_cuando_es_la_unica_categoria(): void
    {
        Category::create(['name' => 'Niños', 'slug' => 'ninos']);

        Http::fake();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString(
            e(CloudinaryUrl::webp(config('storefront.category_images.ninos'))),
            $html,
            'La tarjeta de Niños usa la imagen vigente de la config',
        );
        $this->assertStringNotContainsString('kq7mec', $html);
        Http::assertNothingSent();
    }

    public function test_cambiar_la_config_cambia_la_imagen_de_la_home(): void
    {
        Category::create(['name' => 'Niños', 'slug' => 'ninos']);

        $custom = 'https://res.cloudinary.com/dg6iut6sl/image/upload/v1799999999/tag-q/producto/demo/custom-ninos.jpg';
        config()->set('storefront.category_images.ninos', $custom);

        Http::fake();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString(e(CloudinaryUrl::webp($custom)), $html);
        $this->assertStringNotContainsString(
            e(CloudinaryUrl::webp('https://res.cloudinary.com/dg6iut6sl/image/upload/v1793236131/tag-q/producto/demo/pink-dial.jpg')),
            $html,
            'La home lee la config en cada render, no una copia fija',
        );
        Http::assertNothingSent();
    }
}
