<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Piso de seguridad de dependencias (S4 / P2-07).
 *
 * Fija las versiones mínimas corregidas de la actualización de dependencias:
 * un `composer update` / `npm install` que vuelva a una versión vulnerable
 * falla aquí antes que el CI.
 */
class DependencySecurityFloorTest extends TestCase
{
    public function test_composer_lock_keeps_fixed_security_versions(): void
    {
        $lock = json_decode(file_get_contents(base_path('composer.lock')), true);
        $versions = [];
        foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
            $versions[$package['name']] = $package['version'];
        }

        $floors = [
            'laravel/framework' => '13.46.0',
            'livewire/livewire' => '4.4.9',
            'symfony/http-foundation' => '8.1.12',
            'symfony/http-kernel' => '8.1.12',
            'symfony/routing' => '8.1.12',
            'symfony/mime' => '8.1.12',
            'symfony/mailer' => '8.1.12',
            'guzzlehttp/guzzle' => '7.17.4',
        ];

        foreach ($floors as $package => $floor) {
            $this->assertArrayHasKey($package, $versions, "{$package} ausente en composer.lock");
            $this->assertTrue(
                version_compare(ltrim($versions[$package], 'v'), $floor, '>='),
                "{$package} {$versions[$package]} es menor que la versión corregida {$floor}"
            );
        }
    }

    public function test_package_lock_keeps_fixed_vite_and_ws_versions(): void
    {
        $lock = json_decode(file_get_contents(base_path('package-lock.json')), true);
        $vite = $lock['packages']['node_modules/vite']['version'] ?? null;
        $ws = $lock['packages']['node_modules/ws']['version'] ?? null;

        $this->assertNotNull($vite);
        $this->assertNotNull($ws);
        $this->assertTrue(version_compare($vite, '8.3.3', '>='), "vite {$vite} < 8.3.3");
        // Afectado: ws 8.0.0 - 8.22.2 (GHSA-37g9-w4hg-h9qr).
        $this->assertTrue(version_compare($ws, '8.22.2', '>'), "ws {$ws} sigue en el rango afectado");
    }
}
