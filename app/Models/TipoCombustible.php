<?php

namespace App\Models;

use App\Models\Empleado;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TipoCombustible extends Model
{
    use HasFactory;

    protected $table = 'tipo_combustible';

    protected $fillable = [
        'nombre',
    ];
}
