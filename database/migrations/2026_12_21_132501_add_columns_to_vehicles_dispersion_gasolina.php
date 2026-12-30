<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            $table->string('n_eco')->after('id')->nullable();
            $table->string('ot')->after('id')->nullable();
            $table->foreignId('usuario_final_id')->nullable()->after('registrado_por')->constrained('empleados');
            $table->string('ticket_url')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            $table->dropForeign(['usuario_final_id']);
            $table->dropColumn(['n_eco', 'ot', 'usuario_final_id', 'ticket_url']);
        });
    }
};
