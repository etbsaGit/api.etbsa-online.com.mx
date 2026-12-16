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
            $table->dropForeign(['suc_cargo_id']);
            $table->dropForeign(['depto_cargo_id']);
            $table->dropColumn(['suc_cargo_id', 'depto_cargo_id']);
        });
    }

    public function down(): void
    {
        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            $table->foreignId('suc_cargo_id')->nullable()->constrained('vehicles_suc_cargo_a');
            $table->foreignId('depto_cargo_id')->nullable()->constrained('vehicles_depto_cargo_a');
        });
    }
};
