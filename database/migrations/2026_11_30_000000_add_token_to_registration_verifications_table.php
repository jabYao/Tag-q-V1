<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Liga cada verificación de registro a la sesión que la solicitó y deja de
     * guardar la contraseña en la fila: el hash del token identifica al dueño
     * del pendiente y la contraseña vive cifrada en la sesión.
     */
    public function up(): void
    {
        Schema::table('registration_verifications', function (Blueprint $table) {
            $table->string('token', 64)->nullable()->after('email');
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Los pendientes nuevos no tienen contraseña en la fila; no se pueden
        // restaurar al esquema anterior sin inventarla.
        DB::table('registration_verifications')->whereNull('password')->delete();

        Schema::table('registration_verifications', function (Blueprint $table) {
            $table->dropColumn('token');
            $table->string('password')->nullable(false)->change();
        });
    }
};
