<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pago Wompi aprobado sobre un pedido ya cerrado por TTL.
 *
 * El cierre cancela y devuelve el stock; si el webhook APPROVED llega después,
 * el dinero sí se cobró y el pedido no puede revivir. Esta marca deja el caso
 * visible en el panel para que un administrador gestione el reembolso manual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_orphaned_at')->nullable()->after('paid_manual_reason');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('payment_orphaned_at');
        });
    }
};
