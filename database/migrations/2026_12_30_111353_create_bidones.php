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
        Schema::create('bidones', function (Blueprint $table) {
            $table->id();
            $table->string('edenred_id');
            $table->string('bidon');
            $table->string('etiqueta');
            $table->foreignId('sucursal_id')->constrained('sucursales');
            $table->foreignId('departamento_id')->constrained('departamentos');
            $table->foreignId('responsable_id')->nullable()->constrained('empleados');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bidones');
    }
};
