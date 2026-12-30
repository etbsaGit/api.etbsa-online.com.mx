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
        Schema::create('vehicles_dispersion_modificaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispersion_id')->constrained('vehicles_dispersion_gasolina');
            $table->uuid('grupo_uuid')->nullable()->index();
            $table->string('campo');
            $table->text('valor_antiguo')->nullable();
            $table->text('valor_nuevo');
            $table->text('comentarios')->nullable();
            $table->foreignId('solicitado_por')->constrained('empleados');
            $table->boolean('autorizado')->nullable();
            $table->foreignId('autorizado_por')->nullable()->constrained('empleados');
            $table->timestamp('fecha_autorizado')->nullable();
            $table->text('comentarios_autorizacion')->nullable();

            $table->timestamps();

            // índices para consultar rápido pendientes por solicitud y campo
            $table->index(['dispersion_id', 'autorizado'], 'idx_vdm_dispersion_autorizado');
            $table->index(['dispersion_id', 'campo'], 'idx_vdm_dispersion_campo');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('vehicles_dispersion_modificaciones');
    }
};
