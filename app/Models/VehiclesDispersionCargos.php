<?php

namespace App\Models;

use App\Traits\FilterableModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class VehiclesDispersionCargos extends Model
{
    use HasFactory, FilterableModel;

    protected $table = 'vehicles_dispersion_cargos';

    protected $fillable = [
        'dispersion_id',
        'sucursal_id',
        'depto_id',
        'porcentaje'
    ];

    protected $casts = [
        'porcentaje' => 'float',
    ];

    public function dispersion()
    {
        return $this->belongsTo(VehiclesDispersionGasolina::class, 'dispersion_id');
    }

    public function sucursalCargo()
    {
        return $this->belongsTo(CargoASucursales::class, 'sucursal_id');
    }
    public function deptoCargo()
    {
        return $this->belongsTo(CargoADeptos::class, 'depto_id');
    }
}
