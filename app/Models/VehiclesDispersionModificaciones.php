<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VehiclesDispersionModificaciones extends Model
{
    use HasFactory;

    protected $table = 'vehicles_dispersion_modificaciones';

    public const CAMPOS_PERMITIDOS = [
        'recorrido_url',
        'usuario_final_id',
    ];

    protected $fillable = [
        'dispersion_id',
        'grupo_uuid',
        'campo',
        'valor_antiguo',
        'valor_nuevo',
        'comentarios',
        'solicitado_por',
        'autorizado',
        'autorizado_por',
        'fecha_autorizado',
        'comentarios_autorizacion',
    ];

    protected $casts = [
        'dispersion_id' => 'integer',
        'solicitado_por' => 'integer',
        'autorizado' => 'boolean',
        'autorizado_por' => 'integer',
        'fecha_autorizado' => 'datetime',
    ];

    public function dispersion()
    {
        return $this->belongsTo(VehiclesDispersionGasolina::class, 'dispersion_id');
    }

    public function solicitante()
    {
        return $this->belongsTo(Empleado::class, 'solicitado_por');
    }

    public function autorizador()
    {
        return $this->belongsTo(Empleado::class, 'autorizado_por');
    }
}
