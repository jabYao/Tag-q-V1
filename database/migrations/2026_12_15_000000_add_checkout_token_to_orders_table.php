<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token de idempotencia del intento de checkout (P2-05).
 *
 * El checkout público guarda el token del intento en el pedido. El índice
 * único impide que dos peticiones concurrentes del mismo intento creen dos
 * pedidos: la segunda choca con la restricción y devuelve el pedido ya creado.
 * Las filas históricas quedan en NULL (PostgreSQL permite múltiples NULL en un
 * índice único).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('checkout_token')->nullable()->after('code');
            $table->unique('checkout_token');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['checkout_token']);
            $table->dropColumn('checkout_token');
        });
    }
};
