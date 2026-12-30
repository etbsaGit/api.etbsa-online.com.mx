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
            $table->index(['is_automatica', 'estatus_id', 'created_at'], 'idx_vdg_auto_estatus_created');
            $table->index(['is_automatica', 'estatus_id', 'fecha_requerida'], 'idx_vdg_auto_fecha_req');
            $table->index(['vehicle_id', 'evidencia_pendiente', 'id'], 'idx_vdg_vehicle_evidencia_id');
            $table->index(['vehicle_id', 'km_evento'], 'idx_vdg_vehicle_km');
            $table->index(['solicitado_por', 'estatus_id'], 'idx_vdg_solicitado_estatus');
        });

        Schema::table('vehicles_dispersion_notificados', function (Blueprint $table) {
            $table->index(['notificado_id', 'dispersion_id'], 'idx_vdn_notificado_dispersion');
            $table->index(['dispersion_id', 'notificado_id'], 'idx_vdn_dispersion_notificado');
        });

        Schema::table('vehicles_dispersion_cargos', function (Blueprint $table) {
            $table->index(['sucursal_id', 'depto_id', 'dispersion_id'], 'idx_vdc_sucursal_depto_disp');
        });

        Schema::table('vehicles_gasolina_bitacora', function (Blueprint $table) {
            $table->index(['dispersion_id', 'created_at'], 'idx_vgb_dispersion_created');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicles_dispersion_gasolina', function (Blueprint $table) {
            $table->dropIndex('idx_vdg_auto_estatus_created');
            $table->dropIndex('idx_vdg_auto_fecha_req');
            $table->dropIndex('idx_vdg_vehicle_evidencia_id');
            $table->dropIndex('idx_vdg_vehicle_km');
            $table->dropIndex('idx_vdg_solicitado_estatus');
        });

        Schema::table('vehicles_dispersion_notificados', function (Blueprint $table) {
            $table->dropIndex('idx_vdn_notificado_dispersion');
            $table->dropIndex('idx_vdn_dispersion_notificado');
        });

        Schema::table('vehicles_dispersion_cargos', function (Blueprint $table) {
            $table->dropIndex('idx_vdc_sucursal_depto_disp');
        });

        Schema::table('vehicles_gasolina_bitacora', function (Blueprint $table) {
            $table->dropIndex('idx_vgb_dispersion_created');
        });
    }
};
