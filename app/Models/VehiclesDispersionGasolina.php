<?php

namespace App\Models;

use App\Traits\FilterableModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class VehiclesDispersionGasolina extends Model
{
    use HasFactory, FilterableModel;

    protected $table = 'vehicles_dispersion_gasolina';

    protected $fillable = [
        'tipo_destino',
        'ot',
        'n_eco',
        'vehicle_id',
        'bidon_id',
        'tipo_combustible_id',
        'solicitado_por',
        'registrado_por',
        'usuario_final_id',
        'lts_solicitados',
        'lts_dispersados',
        'km_evento',
        'foto_km_url',
        'evidencia_pendiente',
        'fecha_requerida',
        'recorrido_url',
        'notas',
        'estatus_id',
        'is_automatica',
        'ticket_url',
    ];

    protected $casts = [
        'is_automatica' => 'boolean',
        'evidencia_pendiente' => 'boolean',
        'lts_solicitados' => 'integer',
        'lts_dispersados' => 'integer',
        'km_evento' => 'integer',
        'fecha_requerida' => 'datetime',
    ];

    // -Relations-
    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function bidon()
    {
        return $this->belongsTo(Bidon::class, 'bidon_id');
    }

    public function tipoCombustible()
    {
        return $this->belongsTo(TipoCombustible::class, 'tipo_combustible_id', 'id');
    }

    public function solicitante()
    {
        return $this->belongsTo(Empleado::class, 'solicitado_por');
    }

    public function registrador()
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function usuarioFinal()
    {
        return $this->belongsTo(Empleado::class, 'usuario_final_id');
    }

    public function estatus()
    {
        return $this->belongsTo(Estatus::class, 'estatus_id');
    }

    public function bitacora()
    {
        return $this->hasMany(VehiclesGasolinaBitacora::class, 'dispersion_id')
            ->with('user.empleado')
            ->with('estatus')
            ->orderBy('created_at', 'desc');
    }
    public function notificados()
    {
        return $this->hasMany(VehiclesDispersionNotificados::class, 'dispersion_id')
            ->with('notificado');
    }
    public function cargos()
    {
        return $this->hasMany(VehiclesDispersionCargos::class, 'dispersion_id')
            ->with(['sucursalCargo', 'deptoCargo']);
    }
    public function modificaciones()
    {
        return $this->hasMany(VehiclesDispersionModificaciones::class, 'dispersion_id')
            ->with(['solicitante', 'autorizador'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');
    }

    // -Scope-
    public function scopeFilter(Builder $query, array $filters)
    {
        if (!empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(function (Builder $q) use ($search) {
                $q->where('id', 'LIKE', "%{$search}%");
            });
        }

        if (!empty($filters['tipo_destino'])) {
            $query->where('tipo_destino', $filters['tipo_destino']);
        }

        if (!empty($filters['bidon_id'])) {
            if (is_array($filters['bidon_id'])) {
                $query->whereIn('bidon_id', $filters['bidon_id']);
            } else {
                $query->where('bidon_id', $filters['bidon_id']);
            }
        }

        if (!empty($filters['vehicle_ids']) && is_array($filters['vehicle_ids'])) {
            $query->whereIn('vehicle_id', $filters['vehicle_ids']);
        }

        if (!empty($filters['vehicle_id'])) {
            if (is_array($filters['vehicle_id'])) {
                $query->whereIn('vehicle_id', $filters['vehicle_id']);
            } else {
                $query->where('vehicle_id', $filters['vehicle_id']);
            }
        }

        $solicitadoPor = $filters['solicitado_por'] ?? $filters['solicitante_id'] ?? null;
        if (!empty($solicitadoPor)) {
            $query->where('solicitado_por', $solicitadoPor);
        }

        if (!empty($filters['suc_cargo_id'])) {
            $sucCargoId = (int) $filters['suc_cargo_id'];
            $query->whereHas('cargos', function (Builder $q) use ($sucCargoId) {
                $q->where('sucursal_id', $sucCargoId);
            });
        }

        if (!empty($filters['depto_cargo_id'])) {
            $deptoCargoId = (int) $filters['depto_cargo_id'];
            $query->whereHas('cargos', function (Builder $q) use ($deptoCargoId) {
                $q->where('depto_id', $deptoCargoId);
            });
        }

        if (!empty($filters['estatus_id'])) {
            if (is_array($filters['estatus_id'])) {
                $query->whereIn('estatus_id', $filters['estatus_id']);
            } else {
                $query->where('estatus_id', $filters['estatus_id']);
            }
        }

        if (isset($filters['is_automatica']) && $filters['is_automatica'] !== '' && $filters['is_automatica'] !== null) {
            $query->where('is_automatica', filter_var($filters['is_automatica'], FILTER_VALIDATE_BOOLEAN));
        }

        if (!empty($filters['fecha_desde'])) {
            $query->whereDate('created_at', '>=', $filters['fecha_desde']);
        }

        if (!empty($filters['fecha_hasta'])) {
            $query->whereDate('created_at', '<=', $filters['fecha_hasta']);
        }

        return $query;
    }
}
