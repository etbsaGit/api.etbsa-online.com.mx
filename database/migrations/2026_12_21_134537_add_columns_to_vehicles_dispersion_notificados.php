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
        Schema::table('vehicles_dispersion_notificados', function (Blueprint $table) {
            $table->boolean('vobo')->nullable();
            $table->text('comentarios')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicles_dispersion_notificados', function (Blueprint $table) {
            $table->dropColumn(['vobo', 'comentarios']);
        });
    }
};
