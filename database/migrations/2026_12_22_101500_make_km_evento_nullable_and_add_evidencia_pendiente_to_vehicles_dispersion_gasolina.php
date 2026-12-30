<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE vehicles_dispersion_gasolina MODIFY km_evento INT NULL');

        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            if (!Schema::hasColumn('vehicles_dispersion_gasolina', 'evidencia_pendiente')) {
                $table->boolean('evidencia_pendiente')->default(false)->after('foto_km_url');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            if (Schema::hasColumn('vehicles_dispersion_gasolina', 'evidencia_pendiente')) {
                $table->dropColumn('evidencia_pendiente');
            }
        });

        DB::statement('ALTER TABLE vehicles_dispersion_gasolina MODIFY km_evento INT NOT NULL');
    }
};
