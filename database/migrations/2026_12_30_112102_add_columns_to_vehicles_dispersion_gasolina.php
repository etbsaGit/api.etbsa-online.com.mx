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
            $table->foreignId('bidon_id')->nullable()->after('vehicle_id')->constrained('bidones');
            $table->string('tipo_destino')->default('vehiculo')->after('id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            //
        });
    }
};
