<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Bidon extends Model
{
    use HasFactory;

    protected $table = 'bidones';

    protected $fillable = [
        'edenred_id',
        'bidon',
        'etiqueta',
        'sucursal_id',
        'departamento_id',
        'responsable_id',
    ];

    public function scopeFilter(Builder $query, array $filters)
    {
        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('edenred_id', 'LIKE', '%' . $search . '%')
                    ->orWhere('bidon', 'LIKE', '%' . $search . '%')
                    ->orWhere('etiqueta', 'LIKE', '%' . $search . '%')
                    ->orWhereHas('sucursal', function ($qSuc) use ($search) {
                        $qSuc->where('nombre', 'LIKE', '%' . $search . '%');
                    })
                    ->orWhereHas('departamento', function ($qDep) use ($search) {
                        $qDep->where('nombre', 'LIKE', '%' . $search . '%');
                    })
                    ->orWhereHas('responsable', function ($qEmp) use ($search) {
                        $qEmp->where('nombre', 'LIKE', '%' . $search . '%')
                            ->orWhere('segundo_nombre', 'LIKE', '%' . $search . '%')
                            ->orWhere('apellido_paterno', 'LIKE', '%' . $search . '%')
                            ->orWhere('apellido_materno', 'LIKE', '%' . $search . '%');
                    });
            });
        }

        if (!empty($filters['sucursal_id'])) {
            $query->where('sucursal_id', $filters['sucursal_id']);
        }

        if (!empty($filters['departamento_id'])) {
            $query->where('departamento_id', $filters['departamento_id']);
        }

        if (!empty($filters['responsable_id'])) {
            $query->where('responsable_id', $filters['responsable_id']);
        }

        return $query;
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function departamento()
    {
        return $this->belongsTo(Departamento::class, 'departamento_id');
    }

    public function responsable()
    {
        return $this->belongsTo(Empleado::class, 'responsable_id');
    }
}
