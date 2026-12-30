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
            $table->foreignId('tipo_combustible_id')->nullable()->constrained('tipo_combustible')->after('lts_dispersados');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            $table->dropForeign(['tipo_combustible_id']);
            $table->dropColumn('tipo_combustible_id');
        });
    }
};
