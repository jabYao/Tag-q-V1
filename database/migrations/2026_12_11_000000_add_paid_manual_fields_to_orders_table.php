<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro auditable del override manual de pago.
 *
 * Wompi es la fuente autoritativa de los pagos en línea: un pedido Wompi solo
 * pasa a pagado por su webhook. Cuando el panel necesita corregir un pago cuya
 * confirmación se perdió, un administrador puede marcarlo pagado con un motivo
 * obligatorio; estas columnas guardan quién, cuándo y por qué.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('paid_manual_at')->nullable()->after('wompi_transaction_id');
            $table->foreignId('paid_manual_by_id')->nullable()->after('paid_manual_at')
                ->constrained('users')->nullOnDelete();
            $table->string('paid_manual_reason', 500)->nullable()->after('paid_manual_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_manual_by_id');
            $table->dropColumn(['paid_manual_at', 'paid_manual_reason']);
        });
    }
};
