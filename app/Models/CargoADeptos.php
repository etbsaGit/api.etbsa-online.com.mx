<?php

namespace App\Models;

use App\Traits\FilterableModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CargoADeptos extends Model
{
    use HasFactory, FilterableModel;

    protected $table = 'cargo_a_deptos';

    protected $fillable = [
        'nombre',
        'sucursal_cargo_id',
        'siglas',
        'encargado_id',
    ];
    public function encargado()
    {
        return $this->belongsTo(Empleado::class, 'encargado_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(CargoASucursales::class, 'sucursal_cargo_id');
    }


    public function scopeFilter(Builder $query, array $filters)
    {
        return $this->scopeFilterSearch($query, $filters, ['nombre', 'siglas']);
    }
}
