<?php

namespace App\Http\Controllers\Api;

use App\Exports\GasolinaDispersionExport;
use App\Models\Bidon;
use App\Models\TipoCombustible;
use App\Models\Vehicle;
use App\Models\Empleado;
use App\Models\Estatus;
use App\Models\CargoADeptos;
use App\Models\CargoASucursales;
use App\Models\VehiclesDispersionAutomatica;
use App\Models\VehiclesDispersionCargos;
use App\Models\VehiclesDispersionGasolina;
use App\Models\VehiclesDispersionModificaciones;
use App\Models\VehiclesDispersionNotificados;
use App\Models\VehiclesGasolinaBitacora;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Http\Controllers\ApiController;
use App\Http\Requests\OrdenCompra\Vehicle\OCGasolinaVehicleRequest;
use App\Jobs\SendGasolinaNotificationsJob;
use App\Mail\OrdenesCompra\Vehicles\SendGasAutorizacion;
use App\Mail\OrdenesCompra\Vehicles\SendGasDispersada;
use App\Mail\OrdenesCompra\Vehicles\SendGasModificacion;
use App\Mail\OrdenesCompra\Vehicles\SendGasNotificado;
use App\Mail\OrdenesCompra\Vehicles\SendGasSolicitud;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Auth;

class OCGasolinaVehicleController extends ApiController
{
    private const DISPERSION_RELATIONS = [
        'vehicle.estatus',
        'vehicle.marca',
        'vehicle.modelo',
        'vehicle.tipo',
        'vehicle.sucursal',
        'vehicle.departamento',
        'vehicle.linea',
        'bidon.sucursal',
        'bidon.departamento',
        'bidon.responsable',
        'tipoCombustible',
        'solicitante.sucursal',
        'solicitante.departamento',
        'usuarioFinal.sucursal',
        'usuarioFinal.departamento',
        'registrador.empleado',
        'cargos.sucursalCargo',
        'cargos.deptoCargo',
        'estatus',
        'bitacora.user.empleado',
        'bitacora.estatus',
        'notificados.notificado',
        'modificaciones.solicitante',
        'modificaciones.autorizador',
    ];

    private const ESTATUS_CACHE_KEY = 'gasolina:estatus_servicio_unidad:v1';
    private const CARGO_SUCURSALES_CACHE_KEY = 'gasolina:cargo_a_sucursales_encargados:v1';

    /**
     * Retorna la colección de estatus de servicio-unidad / servicio_unidad cacheada por 1 hora.
     */
    private function getServicioUnidadEstatus()
    {
        return Cache::remember(self::ESTATUS_CACHE_KEY, 3600, function () {
            return Estatus::whereIn('tipo_estatus', ['servicio-unidad', 'servicio_unidad'])
                ->get(['id', 'nombre', 'color', 'tipo_estatus']);
        });
    }

    /**
     * Busca un estatus de servicio-unidad por nombre (insensible a mayúsculas/espacios) desde caché.
     */
    private function findServicioUnidadEstatus(string $nombre): ?Estatus
    {
        $target = Str::lower(trim($nombre));
        return $this->getServicioUnidadEstatus()->first(
            fn($e) => Str::lower(trim((string) $e->nombre)) === $target
        );
    }

    /**
     * Evita que al serializar una o varias dispersiones se disparen consultas N+1 por los $appends de Empleado.
     */
    private function optimizeDispersionEmpleados($dispersiones): void
    {
        $items = $dispersiones instanceof \Illuminate\Support\Collection ? $dispersiones : collect([$dispersiones]);

        foreach ($items as $disp) {
            if (!$disp) {
                continue;
            }
            if ($disp->relationLoaded('solicitante') && $disp->solicitante) {
                $disp->solicitante->setAppends(['nombreCompleto', 'apellidoCompleto']);
            }
            if ($disp->relationLoaded('usuarioFinal') && $disp->usuarioFinal) {
                $disp->usuarioFinal->setAppends(['nombreCompleto', 'apellidoCompleto']);
            }
            if ($disp->relationLoaded('registrador') && $disp->registrador && $disp->registrador->relationLoaded('empleado') && $disp->registrador->empleado) {
                $disp->registrador->empleado->setAppends(['nombreCompleto', 'apellidoCompleto']);
            }
            if ($disp->relationLoaded('bitacora') && $disp->bitacora) {
                foreach ($disp->bitacora as $bit) {
                    if ($bit->relationLoaded('user') && $bit->user && $bit->user->relationLoaded('empleado') && $bit->user->empleado) {
                        $bit->user->empleado->setAppends(['nombreCompleto', 'apellidoCompleto']);
                    }
                }
            }
            if ($disp->relationLoaded('notificados') && $disp->notificados) {
                foreach ($disp->notificados as $not) {
                    if ($not->relationLoaded('notificado') && $not->notificado) {
                        $not->notificado->setAppends(['nombreCompleto', 'apellidoCompleto']);
                    }
                }
            }
            if ($disp->relationLoaded('modificaciones') && $disp->modificaciones) {
                foreach ($disp->modificaciones as $mod) {
                    if ($mod->relationLoaded('solicitante') && $mod->solicitante) {
                        $mod->solicitante->setAppends(['nombreCompleto', 'apellidoCompleto']);
                    }
                    if ($mod->relationLoaded('autorizador') && $mod->autorizador) {
                        $mod->autorizador->setAppends(['nombreCompleto', 'apellidoCompleto']);
                    }
                }
            }
        }

        // Resuelve etiquetas legibles para modificaciones de usuario_final_id (sin N+1)
        $modEmpleadoIds = [];
        foreach ($items as $disp) {
            if ($disp && $disp->relationLoaded('modificaciones') && $disp->modificaciones) {
                foreach ($disp->modificaciones as $mod) {
                    if ($mod->campo === 'usuario_final_id') {
                        if (!empty($mod->valor_antiguo) && is_numeric($mod->valor_antiguo)) {
                            $modEmpleadoIds[] = (int) $mod->valor_antiguo;
                        }
                        if (!empty($mod->valor_nuevo) && is_numeric($mod->valor_nuevo)) {
                            $modEmpleadoIds[] = (int) $mod->valor_nuevo;
                        }
                    }
                }
            }
        }
        $modEmpleadoIds = array_values(array_unique($modEmpleadoIds));
        $modEmpleadosMap = !empty($modEmpleadoIds)
            ? Empleado::whereIn('id', $modEmpleadoIds)
            ->get(['id', 'nombre', 'segundo_nombre', 'apellido_paterno', 'apellido_materno'])
            ->each(fn($e) => $e->setAppends(['nombreCompleto']))
            ->keyBy('id')
            : collect();

        foreach ($items as $disp) {
            if ($disp && $disp->relationLoaded('modificaciones') && $disp->modificaciones) {
                foreach ($disp->modificaciones as $mod) {
                    if ($mod->campo === 'usuario_final_id') {
                        $oldEmp = (!empty($mod->valor_antiguo) && is_numeric($mod->valor_antiguo))
                            ? $modEmpleadosMap->get((int) $mod->valor_antiguo)
                            : null;
                        $newEmp = (!empty($mod->valor_nuevo) && is_numeric($mod->valor_nuevo))
                            ? $modEmpleadosMap->get((int) $mod->valor_nuevo)
                            : null;
                        $mod->setAttribute('valor_antiguo_label', $oldEmp?->nombreCompleto ?? $mod->valor_antiguo);
                        $mod->setAttribute('valor_nuevo_label', $newEmp?->nombreCompleto ?? $mod->valor_nuevo);
                    } else {
                        $mod->setAttribute('valor_antiguo_label', $mod->valor_antiguo);
                        $mod->setAttribute('valor_nuevo_label', $mod->valor_nuevo);
                    }
                }
            }
        }

        // Adjunta la información de qué sucursal/departamento está a cargo cada notificado (sin consultas N+1)
        $allNotificadoIds = [];
        foreach ($items as $disp) {
            if ($disp && $disp->relationLoaded('notificados') && $disp->notificados) {
                foreach ($disp->notificados as $not) {
                    if (!empty($not->notificado_id)) {
                        $allNotificadoIds[] = (int) $not->notificado_id;
                    }
                }
            }
        }
        $allNotificadoIds = array_values(array_unique($allNotificadoIds));

        if (!empty($allNotificadoIds)) {
            $sucursalesByEncargado = CargoASucursales::whereIn('encargado_id', $allNotificadoIds)
                ->get(['id', 'nombre', 'siglas', 'encargado_id'])
                ->groupBy('encargado_id');

            $deptosByEncargado = CargoADeptos::with('sucursal:id,nombre,siglas')
                ->whereIn('encargado_id', $allNotificadoIds)
                ->get(['id', 'nombre', 'siglas', 'sucursal_cargo_id', 'encargado_id'])
                ->groupBy('encargado_id');

            foreach ($items as $disp) {
                if (!$disp || !$disp->relationLoaded('notificados') || !$disp->notificados) {
                    continue;
                }
                $cargosDisp = $disp->relationLoaded('cargos') && $disp->cargos ? $disp->cargos : collect();

                foreach ($disp->notificados as $not) {
                    $notId = (int) ($not->notificado_id ?? 0);
                    $aCargo = [];
                    $seenKeys = [];

                    // 1. Priorizar coincidencias directas con los cargos de esta solicitud
                    foreach ($cargosDisp as $cargo) {
                        $suc = $cargo->sucursalCargo;
                        $dep = $cargo->deptoCargo;

                        if ($suc && (int) $suc->encargado_id === $notId) {
                            $key = 'suc:' . $suc->id;
                            if (!isset($seenKeys[$key])) {
                                $seenKeys[$key] = true;
                                $aCargo[] = [
                                    'tipo' => 'sucursal',
                                    'sucursal' => $suc->nombre,
                                    'depto' => null,
                                    'label' => "Sucursal: {$suc->nombre}",
                                ];
                            }
                        }

                        if ($dep && (int) $dep->encargado_id === $notId) {
                            $key = 'dep:' . $dep->id;
                            if (!isset($seenKeys[$key])) {
                                $seenKeys[$key] = true;
                                $sucNombre = $suc?->nombre;
                                $aCargo[] = [
                                    'tipo' => 'depto',
                                    'sucursal' => $sucNombre,
                                    'depto' => $dep->nombre,
                                    'label' => $sucNombre
                                        ? "Depto: {$dep->nombre} ({$sucNombre})"
                                        : "Depto: {$dep->nombre}",
                                ];
                            }
                        }
                    }

                    // 2. Si no coincidió en los cargos (ej. encargado de sucursal del solicitante), usar sus asignaciones generales
                    if (empty($aCargo)) {
                        foreach ($sucursalesByEncargado->get($notId, collect()) as $suc) {
                            $key = 'suc:' . $suc->id;
                            if (!isset($seenKeys[$key])) {
                                $seenKeys[$key] = true;
                                $aCargo[] = [
                                    'tipo' => 'sucursal',
                                    'sucursal' => $suc->nombre,
                                    'depto' => null,
                                    'label' => "Sucursal: {$suc->nombre}",
                                ];
                            }
                        }

                        foreach ($deptosByEncargado->get($notId, collect()) as $dep) {
                            $key = 'dep:' . $dep->id;
                            if (!isset($seenKeys[$key])) {
                                $seenKeys[$key] = true;
                                $sucNombre = $dep->sucursal?->nombre;
                                $aCargo[] = [
                                    'tipo' => 'depto',
                                    'sucursal' => $sucNombre,
                                    'depto' => $dep->nombre,
                                    'label' => $sucNombre
                                        ? "Depto: {$dep->nombre} ({$sucNombre})"
                                        : "Depto: {$dep->nombre}",
                                ];
                            }
                        }
                    }

                    $not->setAttribute('a_cargo', $aCargo);
                }
            }
        }
    }

    /**
     * Aplica el ordenamiento de solicitudes.
     * Cuando se filtra por solicitudes automáticas, prioriza hasta arriba las solicitudes
     * pendientes que ya están vencidas o próximas a vencer según fecha_requerida (ASC).
     */
    private function applyDispersionOrdering($query, array $filters): void
    {
        $isAutomatica = isset($filters['is_automatica'])
            && $filters['is_automatica'] !== ''
            && $filters['is_automatica'] !== null
            && filter_var($filters['is_automatica'], FILTER_VALIDATE_BOOLEAN);

        if ($isAutomatica) {
            $closedStatusIds = $this->getServicioUnidadEstatus()
                ->filter(fn($e) => in_array(Str::lower(trim((string) $e->nombre)), ['dispersada', 'no autorizado', 'cancelada'], true))
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->all();

            if (!empty($closedStatusIds)) {
                $idsList = implode(',', $closedStatusIds);
                $query->orderByRaw("CASE WHEN estatus_id NOT IN ({$idsList}) AND fecha_requerida IS NOT NULL THEN 0 WHEN estatus_id NOT IN ({$idsList}) THEN 1 ELSE 2 END ASC")
                    ->orderByRaw("CASE WHEN estatus_id NOT IN ({$idsList}) THEN fecha_requerida END ASC")
                    ->orderBy('fecha_requerida', 'desc')
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc');
                return;
            }

            $query->orderByRaw('CASE WHEN fecha_requerida IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('fecha_requerida', 'asc')
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc');
            return;
        }

        $query->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');
    }

    /**
     * Lista paginada de Dispersiones de Gasolina con sus relaciones y bitácora.
     */
    public function index(Request $request)
    {
        $filters = $request->all();

        $query = VehiclesDispersionGasolina::filter($filters)
            ->with(self::DISPERSION_RELATIONS);

        $this->applyDispersionOrdering($query, $filters);

        $ordenes = $query->paginate(15);

        $this->optimizeDispersionEmpleados($ordenes->getCollection());

        $isAutomaticaFilter = isset($filters['is_automatica'])
            && $filters['is_automatica'] !== ''
            && $filters['is_automatica'] !== null
            ? filter_var($filters['is_automatica'], FILTER_VALIDATE_BOOLEAN)
            : null;

        $response = $ordenes->toArray();
        $response['status_counts'] = $this->getEstatusCounts(null, null, $isAutomaticaFilter);

        return $this->respond($response);
    }

    /**
     * Aplica el alcance de la vista de empleado (/dispersionGasolina):
     * - Dispersiones de las unidades asignadas al empleado, O
     * - Dispersiones de bidones solicitadas/registradas por él o donde sea responsable del bidón.
     */
    private function applyMyIndexScope($query, array $vehicleIds, int $empleadoId, ?int $userId = null, array $assignedBidonIds = []): void
    {
        $query->where(function ($q) use ($vehicleIds, $empleadoId, $userId, $assignedBidonIds) {
            if (!empty($vehicleIds)) {
                $q->whereIn('vehicle_id', $vehicleIds);
            }
            $q->orWhere(function ($qb) use ($empleadoId, $userId, $assignedBidonIds) {
                $qb->where('tipo_destino', 'bidon')
                    ->where(function ($qOwn) use ($empleadoId, $userId, $assignedBidonIds) {
                        $qOwn->where('solicitado_por', $empleadoId);
                        if (!empty($userId)) {
                            $qOwn->orWhere('registrado_por', $userId);
                        }
                        if (!empty($assignedBidonIds)) {
                            $qOwn->orWhereIn('bidon_id', $assignedBidonIds);
                        }
                    });
            });
        });
    }

    /**
     * Lista paginada de Dispersiones de Gasolina de los vehículos asignados al empleado autenticado
     * (sin importar quién realizó la solicitud) y de sus solicitudes de bidones.
     */
    public function myIndex(Request $request)
    {
        $user = $request->user();
        $empleado = $user?->empleado;

        $vehicleIds = [];
        $assignedBidonIds = [];
        if ($empleado) {
            $vehicleIds = $empleado->vehicles()->pluck('vehicles.id')->toArray();
            if ($empleado->vehicle_id && !in_array((int) $empleado->vehicle_id, array_map('intval', $vehicleIds), true)) {
                $vehicleIds[] = (int) $empleado->vehicle_id;
            }
            $vehicleIds = array_values(array_unique(array_filter(array_map('intval', $vehicleIds))));

            $assignedBidonIds = Bidon::where('responsable_id', $empleado->id)
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->all();
        }

        if (!$empleado) {
            $cargoMiSucursalCount = 0;
            if ($user && $user->hasRole('Admin')) {
                $cargoMiSucursalCount = VehiclesDispersionGasolina::count();
            }

            $solicitado = $this->findServicioUnidadEstatus('Solicitado');
            $porDispersar = $this->findServicioUnidadEstatus('Por dispersar');
            $dispersado = $this->findServicioUnidadEstatus('Dispersada');
            $noAutorizado = $this->findServicioUnidadEstatus('No Autorizado');
            $cancelada = $this->findServicioUnidadEstatus('Cancelada');

            return $this->respond([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'next_page_url' => null,
                'prev_page_url' => null,
                'total' => 0,
                'assigned_vehicle' => null,
                'assigned_vehicles' => [],
                'status_counts' => [
                    'solicitado' => 0,
                    'por_dispersar' => 0,
                    'dispersado' => 0,
                    'no_autorizado' => 0,
                    'cancelada' => 0,
                    'manuales' => 0,
                    'automaticas' => 0,
                    'cargo_mi_sucursal' => (int) $cargoMiSucursalCount,
                    'solicitado_id' => $solicitado?->id,
                    'por_dispersar_id' => $porDispersar?->id,
                    'dispersado_id' => $dispersado?->id,
                    'no_autorizado_id' => $noAutorizado?->id,
                    'cancelada_id' => $cancelada?->id,
                ],
            ]);
        }

        $filters = $request->all();
        unset($filters['solicitado_por'], $filters['solicitante_id'], $filters['vehicle_ids']);

        $filteringSpecificVehicle = !empty($filters['vehicle_id']) && in_array((int) $filters['vehicle_id'], $vehicleIds, true);
        if ($filteringSpecificVehicle) {
            $filters['vehicle_id'] = (int) $filters['vehicle_id'];
        } else {
            unset($filters['vehicle_id']);
        }

        $query = VehiclesDispersionGasolina::filter($filters)
            ->with(self::DISPERSION_RELATIONS);

        if (!$filteringSpecificVehicle) {
            $this->applyMyIndexScope($query, $vehicleIds, (int) $empleado->id, $user?->id ? (int) $user->id : null, $assignedBidonIds);
        }

        $this->applyDispersionOrdering($query, $filters);

        $ordenes = $query->paginate(15);

        $this->optimizeDispersionEmpleados($ordenes->getCollection());

        $assignedVehicles = collect();
        if (!empty($vehicleIds)) {
            $maxKmsGasolina = DB::table('vehicles_dispersion_gasolina')
                ->whereIn('vehicle_id', $vehicleIds)
                ->whereNotNull('km_evento')
                ->groupBy('vehicle_id')
                ->select('vehicle_id', DB::raw('MAX(km_evento) as ultimo_km'))
                ->pluck('ultimo_km', 'vehicle_id');

            $maxKmsServicios = DB::table('vehicles_detalles_servicio')
                ->whereIn('vehicle_id', $vehicleIds)
                ->whereNotNull('km_evento')
                ->groupBy('vehicle_id')
                ->select('vehicle_id', DB::raw('MAX(km_evento) as ultimo_km'))
                ->pluck('ultimo_km', 'vehicle_id');

            $pendingEvidenceMap = $this->getPendingEvidenceByVehicle($vehicleIds);

            $nowChecklist = Carbon::now();
            $vehiclesWithChecklist = DB::table('vehicles_checklist')
                ->whereIn('vehicle_id', $vehicleIds)
                ->where('trimestre_revision', (int) $nowChecklist->quarter)
                ->whereYear('fecha_revision', (int) $nowChecklist->year)
                ->distinct()
                ->pluck('vehicle_id')
                ->map(fn($id) => (int) $id)
                ->flip();

            $assignedVehicles = Vehicle::with(['estatus', 'marca', 'modelo', 'tipo', 'sucursal', 'departamento', 'linea'])
                ->whereIn('id', $vehicleIds)
                ->get()
                ->map(function ($v) use ($maxKmsGasolina, $maxKmsServicios, $pendingEvidenceMap, $vehiclesWithChecklist) {
                    $kmGas = isset($maxKmsGasolina[$v->id]) ? (int) $maxKmsGasolina[$v->id] : 0;
                    $kmServ = isset($maxKmsServicios[$v->id]) ? (int) $maxKmsServicios[$v->id] : 0;
                    $v->ultimo_km = max($kmGas, $kmServ);
                    $v->pending_evidence_dispersion = $pendingEvidenceMap[$v->id] ?? null;
                    $v->checklist_trimestre_actual = isset($vehiclesWithChecklist[(int) $v->id]);
                    return $v;
                });
        }

        $isAutomaticaFilter = isset($filters['is_automatica'])
            && $filters['is_automatica'] !== ''
            && $filters['is_automatica'] !== null
            ? filter_var($filters['is_automatica'], FILTER_VALIDATE_BOOLEAN)
            : null;

        $myScope = [
            'vehicle_ids' => $vehicleIds,
            'empleado_id' => (int) $empleado->id,
            'user_id' => $user?->id ? (int) $user->id : null,
            'bidon_ids' => $assignedBidonIds,
        ];

        $response = $ordenes->toArray();
        $response['assigned_vehicle'] = $assignedVehicles->first();
        $response['assigned_vehicles'] = $assignedVehicles;
        $response['status_counts'] = $this->getEstatusCounts(null, null, $isAutomaticaFilter, null, $myScope);

        return $this->respond($response);
    }

    /**
     * Lista paginada de Dispersiones de Gasolina para la pestaña "Cargo a mi Sucursal/Departamento".
     * - Admin: ve todas las solicitudes con su lista de notificados.
     * - Empleado: solo ve las solicitudes donde fue notificado (encargado de sucursal/depto cargo o notificado).
     */
    public function notificadosIndex(Request $request)
    {
        $user = $request->user();
        $empleado = $user?->empleado;
        $isAdmin = $user && $user->hasRole('Admin');

        if (!$isAdmin && !$empleado) {
            return $this->respond([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'next_page_url' => null,
                'prev_page_url' => null,
                'total' => 0,
                'status_counts' => $this->getEstatusCounts(null, null, null, null),
            ]);
        }

        $filters = $request->all();
        unset($filters['is_automatica'], $filters['solicitado_por'], $filters['solicitante_id']);

        $query = VehiclesDispersionGasolina::filter($filters)
            ->with(self::DISPERSION_RELATIONS);

        if (!$isAdmin) {
            $query->whereHas('notificados', function ($q) use ($empleado) {
                $q->where('notificado_id', $empleado->id);
            });
        }

        $query->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        $ordenes = $query->paginate(15);

        $this->optimizeDispersionEmpleados($ordenes->getCollection());

        $response = $ordenes->toArray();
        $response['status_counts'] = $this->getEstatusCounts(
            null,
            null,
            null,
            $isAdmin ? null : $empleado->id
        );

        return $this->respond($response);
    }

    /**
     * Registra la confirmación de enterado (Vo.Bo. SÍ/NO y comentarios) de un notificado.
     * No modifica el estatus ni el flujo de la solicitud; registra el evento en la bitácora.
     */
    public function registrarVoboNotificado(Request $request, int $id)
    {
        $validated = $request->validate([
            'vobo' => ['required', 'boolean'],
            'comentarios' => [
                'nullable',
                'string',
                'max:1000',
                Rule::requiredIf(fn() => $request->has('vobo') && !filter_var($request->input('vobo'), FILTER_VALIDATE_BOOLEAN)),
            ],
        ], [
            'vobo.required' => 'Debe indicar si está de acuerdo (SÍ) o no (NO).',
            'vobo.boolean' => 'El valor de Vo.Bo. no es válido.',
            'comentarios.required' => 'Debe ingresar comentarios cuando marca que no está de acuerdo.',
            'comentarios.max' => 'Los comentarios no pueden exceder 1000 caracteres.',
        ]);

        $user = $request->user();
        $empleado = $user?->empleado;

        if (!$empleado) {
            return $this->respondForbidden('Tu usuario no tiene un empleado asociado para registrar el Vo.Bo.');
        }

        $dispersion = VehiclesDispersionGasolina::findOrFail($id);

        $notificadoRecord = VehiclesDispersionNotificados::where('dispersion_id', $dispersion->id)
            ->where('notificado_id', $empleado->id)
            ->first();

        if (!$notificadoRecord) {
            return $this->respondForbidden('No te encuentras en la lista de notificados de esta solicitud.');
        }

        $vobo = (bool) $validated['vobo'];
        $comentarios = trim((string) ($validated['comentarios'] ?? ''));

        if (!$vobo && $comentarios === '') {
            return response()->json([
                'message' => 'Debe ingresar comentarios cuando marca que no está de acuerdo.',
                'errors' => [
                    'comentarios' => ['Debe ingresar comentarios cuando marca que no está de acuerdo.'],
                ],
            ], 422);
        }

        $ordenFresh = DB::transaction(function () use ($dispersion, $notificadoRecord, $empleado, $vobo, $comentarios) {
            $notificadoRecord->update([
                'vobo' => $vobo,
                'comentarios' => $comentarios !== '' ? $comentarios : null,
            ]);

            $nombreEmpleado = trim((string) ($empleado->nombreCompleto ?? ''));
            if ($nombreEmpleado === '') {
                $nombreEmpleado = trim(($empleado->nombre ?? '') . ' ' . ($empleado->apellido_paterno ?? ''));
            }

            $voboTexto = $vobo ? 'SÍ (De acuerdo)' : 'NO (En desacuerdo)';
            $comentarioBitacora = "Enterado por {$nombreEmpleado} — Vo.Bo.: {$voboTexto}";
            if ($comentarios !== '') {
                $comentarioBitacora .= " — Comentarios: {$comentarios}";
            }

            $this->insertBitacora(
                $dispersion->id,
                (int) $dispersion->estatus_id,
                $comentarioBitacora
            );

            return $dispersion->fresh(self::DISPERSION_RELATIONS);
        });

        $this->optimizeDispersionEmpleados($ordenFresh);

        return $this->respond($ordenFresh, 'Confirmación de enterado registrada correctamente.');
    }

    /**
     * Determina si el usuario autenticado tiene permiso para autorizar/rechazar modificaciones
     * sobre una solicitud de dispersión de gasolina.
     */
    private function canAutorizarModificacionGasolina($user): bool
    {
        if (!$user) {
            return false;
        }
        if (
            $user->hasRole('Admin') ||
            $user->hasRole('Director administrativo') ||
            $user->hasRole('Coordinador de compras')
        ) {
            return true;
        }
        $puesto = Str::lower((string) ($user->empleado?->puesto?->nombre ?? ''));
        return str_contains($puesto, 'director administrativo')
            || str_contains($puesto, 'coordinador de compras');
    }

    /**
     * Lista el historial de modificaciones (pendientes, autorizadas y rechazadas) de una solicitud.
     */
    public function getModificaciones(int $id)
    {
        $dispersion = VehiclesDispersionGasolina::with(['modificaciones.solicitante', 'modificaciones.autorizador'])
            ->findOrFail($id);

        $this->optimizeDispersionEmpleados($dispersion);

        return $this->respond($dispersion->modificaciones);
    }

    /**
     * Registra una solicitud de modificación (recorrido_url y/o usuario_final_id)
     * cuando la dispersión ya se encuentra Autorizada, Por dispersar o Dispersada.
     * Los cambios quedan pendientes hasta ser autorizados.
     */
    public function solicitarModificacion(Request $request, int $id)
    {
        $dispersion = VehiclesDispersionGasolina::with('estatus')->findOrFail($id);

        $estatusNombre = Str::lower(trim((string) ($dispersion->estatus?->nombre ?? '')));
        $estatusPermitidos = ['autorizado', 'autorizada', 'por dispersar', 'dispersada', 'dispersado'];
        if (!in_array($estatusNombre, $estatusPermitidos, true)) {
            return response()->json([
                'message' => 'Solo se pueden solicitar modificaciones con autorización cuando la solicitud está Autorizada, Por dispersar o Dispersada.',
            ], 422);
        }

        $user = $request->user();
        $empleado = $user?->empleado;
        if (!$empleado) {
            return $this->respondForbidden('Tu usuario no tiene un empleado asociado para solicitar modificaciones.');
        }

        // Normaliza los cambios aceptando tanto `cambios: [{ campo, valor_nuevo }]`
        // como campos directos `recorrido_url` y/o `usuario_final_id`.
        $rawCambios = [];
        if (is_array($request->input('cambios')) && count($request->input('cambios')) > 0) {
            $rawCambios = $request->input('cambios');
        } else {
            if ($request->has('recorrido_url')) {
                $rawCambios[] = [
                    'campo' => 'recorrido_url',
                    'valor_nuevo' => $request->input('recorrido_url'),
                ];
            }
            if ($request->has('usuario_final_id')) {
                $rawCambios[] = [
                    'campo' => 'usuario_final_id',
                    'valor_nuevo' => $request->input('usuario_final_id'),
                ];
            }
        }

        if (empty($rawCambios)) {
            return response()->json([
                'message' => 'Debe especificar al menos un campo a modificar (recorrido_url o usuario_final_id).',
                'errors' => [
                    'cambios' => ['Debe especificar al menos un campo a modificar (recorrido_url o usuario_final_id).'],
                ],
            ], 422);
        }

        $validatedBase = $request->validate([
            'comentarios' => ['nullable', 'string', 'max:1000'],
        ], [
            'comentarios.max' => 'Los comentarios no pueden exceder 1000 caracteres.',
        ]);

        $comentarios = trim((string) ($validatedBase['comentarios'] ?? ''));

        $cambiosPreparados = [];
        $camposEnPeticion = [];

        foreach ($rawCambios as $idx => $item) {
            $campo = trim((string) ($item['campo'] ?? ''));
            if (!in_array($campo, VehiclesDispersionModificaciones::CAMPOS_PERMITIDOS, true)) {
                return response()->json([
                    'message' => "El campo '{$campo}' no está permitido para modificación. Solo se permite recorrido_url y usuario_final_id.",
                    'errors' => ["cambios.{$idx}.campo" => ["Campo no permitido: {$campo}."]],
                ], 422);
            }

            if (in_array($campo, $camposEnPeticion, true)) {
                continue;
            }
            $camposEnPeticion[] = $campo;

            $valorNuevoRaw = $item['valor_nuevo'] ?? null;

            if ($campo === 'recorrido_url') {
                $valorNuevo = trim((string) $valorNuevoRaw);
                if ($valorNuevo === '' || !filter_var($valorNuevo, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $valorNuevo)) {
                    return response()->json([
                        'message' => 'La nueva URL de ruta (recorrido_url) no es válida.',
                        'errors' => ['recorrido_url' => ['Debe ingresar una URL válida que inicie con http:// o https://.']],
                    ], 422);
                }
                $valorAntiguo = $dispersion->recorrido_url !== null ? trim((string) $dispersion->recorrido_url) : null;
                if ($valorAntiguo === $valorNuevo) {
                    return response()->json([
                        'message' => 'La nueva URL de ruta es igual a la actual.',
                        'errors' => ['recorrido_url' => ['La nueva URL de ruta es igual a la actual.']],
                    ], 422);
                }
            } else {
                // usuario_final_id
                if ($valorNuevoRaw === null || $valorNuevoRaw === '' || !is_numeric($valorNuevoRaw)) {
                    return response()->json([
                        'message' => 'Debe seleccionar un usuario final válido.',
                        'errors' => ['usuario_final_id' => ['Debe seleccionar un usuario final válido.']],
                    ], 422);
                }
                $empId = (int) $valorNuevoRaw;
                if (!Empleado::where('id', $empId)->exists()) {
                    return response()->json([
                        'message' => 'El empleado seleccionado como usuario final no existe.',
                        'errors' => ['usuario_final_id' => ['El empleado seleccionado no existe.']],
                    ], 422);
                }
                $valorNuevo = (string) $empId;
                $valorAntiguo = $dispersion->usuario_final_id !== null ? (string) ((int) $dispersion->usuario_final_id) : null;
                if ($valorAntiguo === $valorNuevo) {
                    return response()->json([
                        'message' => 'El nuevo usuario final es igual al actual.',
                        'errors' => ['usuario_final_id' => ['El nuevo usuario final es igual al actual.']],
                    ], 422);
                }
            }

            $yaPendiente = VehiclesDispersionModificaciones::where('dispersion_id', $dispersion->id)
                ->where('campo', $campo)
                ->whereNull('autorizado')
                ->exists();

            if ($yaPendiente) {
                $campoLabel = $campo === 'recorrido_url' ? 'Ruta' : 'Usuario Final';
                return response()->json([
                    'message' => "Ya existe una solicitud de modificación pendiente de autorización para {$campoLabel}.",
                    'errors' => [$campo => ["Ya existe una modificación pendiente para {$campoLabel}."]],
                ], 422);
            }

            $cambiosPreparados[] = [
                'campo' => $campo,
                'valor_antiguo' => $valorAntiguo,
                'valor_nuevo' => $valorNuevo,
            ];
        }

        $grupoUuid = (string) Str::uuid();

        $ordenFresh = DB::transaction(function () use ($dispersion, $empleado, $cambiosPreparados, $comentarios, $grupoUuid) {
            $camposLabels = [];

            foreach ($cambiosPreparados as $cambio) {
                VehiclesDispersionModificaciones::create([
                    'dispersion_id' => $dispersion->id,
                    'grupo_uuid' => $grupoUuid,
                    'campo' => $cambio['campo'],
                    'valor_antiguo' => $cambio['valor_antiguo'],
                    'valor_nuevo' => $cambio['valor_nuevo'],
                    'comentarios' => $comentarios !== '' ? $comentarios : null,
                    'solicitado_por' => $empleado->id,
                    'autorizado' => null,
                ]);
                $camposLabels[] = $cambio['campo'] === 'recorrido_url' ? 'Ruta' : 'Usuario Final';
            }

            $comentarioBitacora = 'Se solicitó modificación pendiente de autorización en: ' . implode(', ', $camposLabels);
            if ($comentarios !== '') {
                $comentarioBitacora .= " — Motivo: {$comentarios}";
            }

            $this->insertBitacora(
                $dispersion->id,
                (int) $dispersion->estatus_id,
                $comentarioBitacora
            );

            return $dispersion->fresh(self::DISPERSION_RELATIONS);
        });

        $this->optimizeDispersionEmpleados($ordenFresh);

        $dispersionId = $dispersion->id;
        $createdByUserId = $user?->id;
        SendGasolinaNotificationsJob::dispatch('modificacion', $dispersionId, [
            'grupo_uuid' => $grupoUuid,
            'created_by_user_id' => $createdByUserId,
        ])->afterCommit();

        return $this->respond($ordenFresh, 'Solicitud de modificación registrada y enviada a autorización.', 201);
    }

    /**
     * Autoriza o rechaza una modificación pendiente (o todo su grupo si aplicar_grupo = true).
     * Si se autoriza, aplica los cambios a vehicles_dispersion_gasolina conservando el historial.
     */
    public function autorizarModificacion(Request $request, int $modificacionId)
    {
        $user = $request->user();
        if (!$this->canAutorizarModificacionGasolina($user)) {
            return $this->respondForbidden('No tienes permisos para autorizar o rechazar modificaciones.');
        }

        $validated = $request->validate([
            'autorizado' => ['required', 'boolean'],
            'comentarios_autorizacion' => [
                'nullable',
                'string',
                'max:1000',
                Rule::requiredIf(fn() => $request->has('autorizado') && !filter_var($request->input('autorizado'), FILTER_VALIDATE_BOOLEAN)),
            ],
            'aplicar_grupo' => ['nullable', 'boolean'],
        ], [
            'autorizado.required' => 'Debe indicar si autoriza o rechaza la modificación.',
            'autorizado.boolean' => 'El valor de autorizado no es válido.',
            'comentarios_autorizacion.required' => 'Debe indicar el motivo cuando rechaza una modificación.',
            'comentarios_autorizacion.max' => 'Los comentarios de autorización no pueden exceder 1000 caracteres.',
        ]);

        $modificacion = VehiclesDispersionModificaciones::with('dispersion')->findOrFail($modificacionId);

        if ($modificacion->autorizado !== null) {
            return response()->json([
                'message' => 'Esta modificación ya fue procesada anteriormente.',
            ], 422);
        }

        $autorizado = (bool) $validated['autorizado'];
        $comentariosAut = trim((string) ($validated['comentarios_autorizacion'] ?? ''));
        $aplicarGrupo = filter_var($validated['aplicar_grupo'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (!$autorizado && $comentariosAut === '') {
            return response()->json([
                'message' => 'Debe indicar el motivo cuando rechaza una modificación.',
                'errors' => [
                    'comentarios_autorizacion' => ['Debe indicar el motivo cuando rechaza una modificación.'],
                ],
            ], 422);
        }

        $dispersion = $modificacion->dispersion;
        $autorizadorEmpleadoId = $user?->empleado?->id;

        $ordenFresh = DB::transaction(function () use (
            $dispersion,
            $modificacion,
            $autorizado,
            $comentariosAut,
            $aplicarGrupo,
            $autorizadorEmpleadoId
        ) {
            $modsAProcesar = ($aplicarGrupo && !empty($modificacion->grupo_uuid))
                ? VehiclesDispersionModificaciones::where('dispersion_id', $dispersion->id)
                ->where('grupo_uuid', $modificacion->grupo_uuid)
                ->whereNull('autorizado')
                ->get()
                : collect([$modificacion]);

            $camposProcesados = [];
            $updatesDispersion = [];
            $ahora = now();

            foreach ($modsAProcesar as $mod) {
                $campo = $mod->campo;
                if (!in_array($campo, VehiclesDispersionModificaciones::CAMPOS_PERMITIDOS, true)) {
                    continue;
                }

                $updateMod = [
                    'autorizado' => $autorizado,
                    'autorizado_por' => $autorizadorEmpleadoId,
                    'fecha_autorizado' => $ahora,
                    'comentarios_autorizacion' => $comentariosAut !== '' ? $comentariosAut : null,
                ];

                if ($autorizado) {
                    // Asegura que valor_antiguo refleje el valor real justo antes de sobrescribir
                    $valorActual = $dispersion->{$campo};
                    $updateMod['valor_antiguo'] = $valorActual !== null ? (string) $valorActual : null;

                    $updatesDispersion[$campo] = $campo === 'usuario_final_id'
                        ? (int) $mod->valor_nuevo
                        : trim((string) $mod->valor_nuevo);
                }

                $mod->update($updateMod);
                $camposProcesados[] = $campo === 'recorrido_url' ? 'Ruta' : 'Usuario Final';
            }

            if ($autorizado && !empty($updatesDispersion)) {
                $dispersion->update($updatesDispersion);
            }

            $accionTexto = $autorizado
                ? 'Modificación AUTORIZADA y aplicada en: '
                : 'Modificación RECHAZADA en: ';
            $comentarioBitacora = $accionTexto . implode(', ', array_unique($camposProcesados));
            if ($comentariosAut !== '') {
                $comentarioBitacora .= " — Comentarios: {$comentariosAut}";
            }

            $this->insertBitacora(
                $dispersion->id,
                (int) $dispersion->estatus_id,
                $comentarioBitacora
            );

            return $dispersion->fresh(self::DISPERSION_RELATIONS);
        });

        $this->optimizeDispersionEmpleados($ordenFresh);

        $msg = $autorizado
            ? 'Modificación autorizada y aplicada correctamente.'
            : 'Modificación rechazada correctamente.';

        return $this->respond($ordenFresh, $msg);
    }

    /**
     * Resuelve los IDs de empleados a notificar automáticamente:
     * - Encargado de cada sucursal cargo
     * - Encargado de cada departamento cargo en esa sucursal
     * - Encargado de la sucursal del solicitante (buscada en CargoASucursales)
     */
    private function resolveAutoNotificadosIds(array $cargos, ?int $solicitadoPor): array
    {
        $ids = [];

        $sucursalIds = array_values(array_unique(array_filter(array_map(
            fn($c) => isset($c['sucursal_id']) ? (int) $c['sucursal_id'] : 0,
            $cargos
        ))));

        $deptoIds = array_values(array_unique(array_filter(array_map(
            fn($c) => isset($c['depto_id']) ? (int) $c['depto_id'] : 0,
            $cargos
        ))));

        if (!empty($sucursalIds)) {
            $sucEncargados = CargoASucursales::whereIn('id', $sucursalIds)
                ->whereNotNull('encargado_id')
                ->pluck('encargado_id')
                ->all();
            $ids = array_merge($ids, $sucEncargados);
        }

        if (!empty($deptoIds)) {
            $deptoEncargados = CargoADeptos::whereIn('id', $deptoIds)
                ->whereNotNull('encargado_id')
                ->pluck('encargado_id')
                ->all();
            $ids = array_merge($ids, $deptoEncargados);
        }

        if (!empty($solicitadoPor)) {
            $solicitante = Empleado::with('sucursal:id,nombre')->find($solicitadoPor, ['id', 'sucursal_id']);
            $sucNombre = trim((string) ($solicitante?->sucursal?->nombre ?? ''));
            if ($sucNombre !== '') {
                $targetNorm = Str::lower(Str::ascii($sucNombre));
                $sucursalesEncargados = Cache::remember(self::CARGO_SUCURSALES_CACHE_KEY, 600, function () {
                    return CargoASucursales::whereNotNull('encargado_id')
                        ->get(['id', 'nombre', 'encargado_id']);
                });
                $matchedSuc = $sucursalesEncargados->first(function ($suc) use ($targetNorm) {
                    return Str::lower(Str::ascii(trim((string) $suc->nombre))) === $targetNorm;
                });
                if ($matchedSuc && $matchedSuc->encargado_id) {
                    $ids[] = (int) $matchedSuc->encargado_id;
                }
            }
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * Registra una nueva Solicitud de Dispersión de Gasolina.
     */
    public function store(OCGasolinaVehicleRequest $request)
    {
        $validated = $request->validated();

        $estatus = $this->findServicioUnidadEstatus('Solicitado');
        if (!$estatus) {
            return response()->json([
                'message' => 'No se encontró el estatus "Solicitado" para el tipo de estatus servicio-unidad.',
            ], 500);
        }
        $estatus_id = $estatus->id;

        $tipoDestino = ($validated['tipo_destino'] ?? 'vehiculo') === 'bidon' ? 'bidon' : 'vehiculo';
        $isBidon = $tipoDestino === 'bidon';

        $solicitadoPor = $validated['solicitado_por'] ?? auth()->user()?->empleado?->id ?? null;
        $kmEvento = (!$isBidon && array_key_exists('km_evento', $validated) && $validated['km_evento'] !== null && $validated['km_evento'] !== '')
            ? (int) $validated['km_evento']
            : null;

        $cargos = $validated['cargos'] ?? [];
        $manualNotificados = !empty($validated['notificados_ids']) && is_array($validated['notificados_ids'])
            ? $validated['notificados_ids']
            : [];
        $autoNotificados = $this->resolveAutoNotificadosIds($cargos, $solicitadoPor ? (int) $solicitadoPor : null);
        $uniqueNotificados = array_values(array_unique(array_filter(array_map(
            'intval',
            array_merge($autoNotificados, $manualNotificados)
        ))));

        $fotoInput = $isBidon ? null : ($request->file('foto_km') ?? $request->input('foto_km'));

        DB::beginTransaction();

        try {
            $dispersion = VehiclesDispersionGasolina::create([
                'tipo_destino' => $tipoDestino,
                'ot' => isset($validated['ot']) && trim((string) $validated['ot']) !== '' ? trim((string) $validated['ot']) : null,
                'n_eco' => isset($validated['n_eco']) && trim((string) $validated['n_eco']) !== '' ? trim((string) $validated['n_eco']) : null,
                'vehicle_id' => $isBidon ? null : $validated['vehicle_id'],
                'bidon_id' => $isBidon ? (int) $validated['bidon_id'] : null,
                'tipo_combustible_id' => isset($validated['tipo_combustible_id']) ? (int) $validated['tipo_combustible_id'] : null,
                'solicitado_por' => $solicitadoPor,
                'registrado_por' => auth()->id(),
                'usuario_final_id' => $isBidon ? null : (int) $validated['usuario_final_id'],
                'lts_solicitados' => (int) $validated['lts_solicitados'],
                'lts_dispersados' => isset($validated['lts_dispersados']) ? (int) $validated['lts_dispersados'] : null,
                'km_evento' => $kmEvento,
                'evidencia_pendiente' => $isBidon ? false : ($kmEvento === null || empty($fotoInput)),
                'fecha_requerida' => $validated['fecha_requerida'],
                'recorrido_url' => $isBidon ? null : ($validated['recorrido_url'] ?? null),
                'notas' => $validated['notas'] ?? ($isBidon ? 'Dispersión de gasolina para bidón' : 'Dispersión de gasolina para unidad'),
                'estatus_id' => $estatus_id,
                'is_automatica' => false,
            ]);

            $now = now();
            if (!empty($cargos)) {
                $cargosCount = count($cargos);
                $cargosRows = [];
                foreach ($cargos as $cargo) {
                    $cargosRows[] = [
                        'dispersion_id' => $dispersion->id,
                        'sucursal_id' => (int) $cargo['sucursal_id'],
                        'depto_id' => !empty($cargo['depto_id']) ? (int) $cargo['depto_id'] : null,
                        'porcentaje' => $cargosCount === 1 ? 100.0 : round((float) $cargo['porcentaje'], 2),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                VehiclesDispersionCargos::insert($cargosRows);
            }

            if (!empty($uniqueNotificados)) {
                $notificadosRows = [];
                foreach ($uniqueNotificados as $notificadoId) {
                    $notificadosRows[] = [
                        'dispersion_id' => $dispersion->id,
                        'notificado_id' => $notificadoId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                VehiclesDispersionNotificados::insert($notificadosRows);
            }

            $bitacora = $this->insertBitacora($dispersion->id, $estatus_id, 'Solicitud de dispersión de gasolina creada');
            if (!$bitacora) {
                throw new \Exception('Error al insertar la bitácora');
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }

        // Subida a S3 fuera de la transacción de BD para no retener bloqueos
        if (!$isBidon && !empty($fotoInput)) {
            try {
                $fotoKmUrl = $this->saveFotoKmToS3($fotoInput, $dispersion->id, (int) $validated['vehicle_id']);
                $dispersion->update([
                    'foto_km_url' => $fotoKmUrl,
                    'evidencia_pendiente' => ($kmEvento === null || empty($fotoKmUrl)),
                ]);
            } catch (\Throwable $e) {
                \Log::error("Error subiendo foto_km a S3 en store #{$dispersion->id}: " . $e->getMessage());
                $dispersion->update(['evidencia_pendiente' => true]);
            }
        }

        // Para reactivar correos y push en cola, descomenta la siguiente línea:
        SendGasolinaNotificationsJob::dispatch('solicitud', $dispersion->id)->afterCommit();

        $orden = $dispersion->load(self::DISPERSION_RELATIONS);
        $this->optimizeDispersionEmpleados($orden);

        return $this->respondCreated($orden);
    }

    /**
     * Muestra una Solicitud de Dispersión de Gasolina con sus relaciones y bitácora.
     */
    public function show($id)
    {
        $orden = VehiclesDispersionGasolina::with(self::DISPERSION_RELATIONS)->findOrFail($id);
        $this->optimizeDispersionEmpleados($orden);

        return $this->respond($orden);
    }

    /**
     * Actualiza una Solicitud de Dispersión de Gasolina.
     */
    public function update(OCGasolinaVehicleRequest $request, $id)
    {
        $dispersion = VehiclesDispersionGasolina::with('estatus')->findOrFail($id);
        if (Str::lower(trim((string) ($dispersion->estatus?->nombre ?? ''))) === 'cancelada') {
            return response()->json([
                'message' => 'No se puede editar una solicitud que ha sido cancelada.',
            ], 422);
        }
        $validated = $request->validated();
        $tipoDestino = ($validated['tipo_destino'] ?? $dispersion->tipo_destino ?? 'vehiculo') === 'bidon' ? 'bidon' : 'vehiculo';
        $isBidon = $tipoDestino === 'bidon';

        $fotoInput = $isBidon ? null : ($request->file('foto_km') ?? $request->input('foto_km'));
        $removeFoto = $isBidon ? true : filter_var($request->input('remove_foto_km', false), FILTER_VALIDATE_BOOLEAN);
        $oldFotoToDelete = null;
        $uploadedNewFotoUrl = null;
        $fotoSubida = false;
        $fotoKmUrl = $isBidon ? null : $dispersion->foto_km_url;

        // Subida a S3 fuera de la transacción de BD
        if (!$isBidon && !empty($fotoInput)) {
            $uploadedNewFotoUrl = $this->saveFotoKmToS3($fotoInput, $dispersion->id, (int) $validated['vehicle_id']);
            $oldFotoToDelete = $dispersion->foto_km_url;
            $fotoKmUrl = $uploadedNewFotoUrl;
            $fotoSubida = true;
        } elseif ($removeFoto && !empty($dispersion->foto_km_url)) {
            $oldFotoToDelete = $dispersion->foto_km_url;
            $fotoKmUrl = null;
        }

        try {
            $orden = DB::transaction(function () use (
                $dispersion,
                $validated,
                $tipoDestino,
                $isBidon,
                $fotoKmUrl,
                $fotoSubida
            ) {
                $oldKmEvento = $dispersion->km_evento;
                $oldRecorridoUrl = $dispersion->recorrido_url;

                $kmEvento = (!$isBidon && array_key_exists('km_evento', $validated) && $validated['km_evento'] !== null && $validated['km_evento'] !== '')
                    ? (int) $validated['km_evento']
                    : null;

                $dispersion->update([
                    'tipo_destino' => $tipoDestino,
                    'ot' => array_key_exists('ot', $validated)
                        ? (trim((string) $validated['ot']) !== '' ? trim((string) $validated['ot']) : null)
                        : $dispersion->ot,
                    'n_eco' => array_key_exists('n_eco', $validated)
                        ? (trim((string) $validated['n_eco']) !== '' ? trim((string) $validated['n_eco']) : null)
                        : $dispersion->n_eco,
                    'vehicle_id' => $isBidon ? null : $validated['vehicle_id'],
                    'bidon_id' => $isBidon ? (int) $validated['bidon_id'] : null,
                    'tipo_combustible_id' => array_key_exists('tipo_combustible_id', $validated)
                        ? ($validated['tipo_combustible_id'] ? (int) $validated['tipo_combustible_id'] : null)
                        : $dispersion->tipo_combustible_id,
                    'solicitado_por' => $validated['solicitado_por'] ?? $dispersion->solicitado_por,
                    'usuario_final_id' => $isBidon ? null : (int) $validated['usuario_final_id'],
                    'lts_solicitados' => (int) $validated['lts_solicitados'],
                    'lts_dispersados' => array_key_exists('lts_dispersados', $validated) && $validated['lts_dispersados'] !== null
                        ? (int) $validated['lts_dispersados']
                        : $dispersion->lts_dispersados,
                    'km_evento' => $kmEvento,
                    'foto_km_url' => $fotoKmUrl,
                    'evidencia_pendiente' => $isBidon ? false : ($kmEvento === null || empty($fotoKmUrl)),
                    'fecha_requerida' => $validated['fecha_requerida'] ?? $dispersion->fecha_requerida,
                    'recorrido_url' => $isBidon
                        ? null
                        : (array_key_exists('recorrido_url', $validated)
                            ? $validated['recorrido_url']
                            : $dispersion->recorrido_url),
                    'notas' => $validated['notas'] ?? $dispersion->notas,
                ]);

                $now = now();
                if (array_key_exists('cargos', $validated) && is_array($validated['cargos'])) {
                    $dispersion->cargos()->delete();
                    $cargos = $validated['cargos'];
                    if (!empty($cargos)) {
                        $cargosCount = count($cargos);
                        $cargosRows = [];
                        foreach ($cargos as $cargo) {
                            $cargosRows[] = [
                                'dispersion_id' => $dispersion->id,
                                'sucursal_id' => (int) $cargo['sucursal_id'],
                                'depto_id' => !empty($cargo['depto_id']) ? (int) $cargo['depto_id'] : null,
                                'porcentaje' => $cargosCount === 1 ? 100.0 : round((float) $cargo['porcentaje'], 2),
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                        VehiclesDispersionCargos::insert($cargosRows);
                    }
                }

                $cargosParaNotificar = array_key_exists('cargos', $validated) && is_array($validated['cargos'])
                    ? $validated['cargos']
                    : $dispersion->cargos()->get()->map(fn($c) => [
                        'sucursal_id' => (int) $c->sucursal_id,
                        'depto_id' => (int) $c->depto_id,
                    ])->all();

                $solicitadoPorFinal = $validated['solicitado_por'] ?? $dispersion->solicitado_por;
                $autoNotificados = $this->resolveAutoNotificadosIds(
                    $cargosParaNotificar,
                    $solicitadoPorFinal ? (int) $solicitadoPorFinal : null
                );

                $manualNotificados = array_key_exists('notificados_ids', $validated) && is_array($validated['notificados_ids'])
                    ? $validated['notificados_ids']
                    : [];

                $uniqueNotificados = array_values(array_unique(array_filter(array_map(
                    'intval',
                    array_merge($autoNotificados, $manualNotificados)
                ))));
                if (empty($uniqueNotificados)) {
                    $dispersion->notificados()->delete();
                } else {
                    $dispersion->notificados()
                        ->whereNotIn('notificado_id', $uniqueNotificados)
                        ->delete();
                    $existingIds = $dispersion->notificados()
                        ->pluck('notificado_id')
                        ->map(fn($v) => (int) $v)
                        ->all();
                    $toInsertIds = array_diff($uniqueNotificados, $existingIds);
                    if (!empty($toInsertIds)) {
                        $notRows = [];
                        foreach ($toInsertIds as $notificadoId) {
                            $notRows[] = [
                                'dispersion_id' => $dispersion->id,
                                'notificado_id' => $notificadoId,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                        VehiclesDispersionNotificados::insert($notRows);
                    }
                }

                $evidenciasBitacora = [];
                $kmActualizado = $kmEvento !== null && $kmEvento !== $oldKmEvento;
                if ($fotoSubida && $kmActualizado) {
                    $evidenciasBitacora[] = 'kilometraje (foto del odómetro y KM: ' . number_format($kmEvento) . ' km)';
                } elseif ($fotoSubida) {
                    $evidenciasBitacora[] = 'kilometraje (foto del odómetro)';
                } elseif ($kmActualizado) {
                    $evidenciasBitacora[] = 'kilometraje (' . number_format($kmEvento) . ' km)';
                }
                $newRecorridoUrl = array_key_exists('recorrido_url', $validated)
                    ? $validated['recorrido_url']
                    : $oldRecorridoUrl;
                if (!empty($newRecorridoUrl) && trim((string) $newRecorridoUrl) !== trim((string) ($oldRecorridoUrl ?? ''))) {
                    $evidenciasBitacora[] = 'ruta';
                }

                $comentarioUpdate = !empty($evidenciasBitacora)
                    ? 'Solicitud actualizada — Se subió evidencia de: ' . implode(', ', $evidenciasBitacora)
                    : 'Solicitud de dispersión de gasolina actualizada';

                $bitacora = $this->insertBitacora(
                    $dispersion->id,
                    $validated['estatus_id'] ?? $dispersion->estatus_id,
                    $comentarioUpdate
                );
                if (!$bitacora) {
                    throw new \Exception('Error al insertar la bitácora');
                }

                return $dispersion->load(self::DISPERSION_RELATIONS);
            });
        } catch (\Throwable $e) {
            // Si falló la BD, limpiar el archivo recién subido para no dejar basura en S3
            if (!empty($uploadedNewFotoUrl)) {
                $this->deleteFotoKmFromS3($uploadedNewFotoUrl);
            }
            throw $e;
        }

        // Borrado del archivo anterior en S3 fuera de la transacción de BD
        if (!empty($oldFotoToDelete)) {
            $this->deleteFotoKmFromS3($oldFotoToDelete);
        }

        $this->optimizeDispersionEmpleados($orden);

        return $this->respond($orden);
    }

    /**
     * Actualiza únicamente una evidencia puntual (ruta o foto/evidencia de KM) de una solicitud.
     */
    public function actualizarEvidencia(Request $request, int $id)
    {
        $dispersion = VehiclesDispersionGasolina::with('estatus')->findOrFail($id);
        if (Str::lower(trim((string) ($dispersion->estatus?->nombre ?? ''))) === 'cancelada') {
            return response()->json([
                'message' => 'No se pueden actualizar evidencias de una solicitud cancelada.',
            ], 422);
        }

        $tipo = $request->input('tipo');
        if (!in_array($tipo, ['ruta', 'foto_km', 'ticket'], true)) {
            return response()->json([
                'message' => 'Tipo de evidencia no válido. Debe ser "ruta", "foto_km" o "ticket".',
            ], 422);
        }

        if ($dispersion->tipo_destino === 'bidon' && $tipo !== 'ticket') {
            return response()->json([
                'message' => 'Para solicitudes de bidón únicamente se permite subir evidencia del ticket de bomba.',
            ], 422);
        }

        if ($tipo === 'ticket') {
            $dispersion->loadMissing('estatus');
            $estatusNombre = strtolower(trim((string) ($dispersion->estatus->nombre ?? '')));
            if ($estatusNombre !== 'dispersada') {
                return response()->json([
                    'message' => 'Solo se puede subir el ticket cuando la solicitud tiene estatus "Dispersada".',
                ], 422);
            }

            $request->validate([
                'ticket' => ['required'],
            ], [
                'ticket.required' => 'La foto del ticket es obligatoria.',
            ]);

            $ticketInput = $request->file('ticket') ?? $request->input('ticket');
            $ticketUrl = $this->saveFotoKmToS3(
                $ticketInput,
                $dispersion->id,
                (int) ($dispersion->vehicle_id ?: $dispersion->bidon_id ?: 0),
                'gasolina_tickets',
                'ticket_disp'
            );

            if (!empty($dispersion->ticket_url)) {
                $this->deleteFotoKmFromS3($dispersion->ticket_url);
            }

            $dispersion->update([
                'ticket_url' => $ticketUrl,
            ]);

            $this->insertBitacora(
                $dispersion->id,
                (int) $dispersion->estatus_id,
                'Se subió evidencia de ticket'
            );

            $ordenFresh = $dispersion->fresh(self::DISPERSION_RELATIONS);
            $this->optimizeDispersionEmpleados($ordenFresh);

            return $this->respond($ordenFresh, 'Ticket subido correctamente.');
        }

        if ($tipo === 'ruta') {
            $validated = $request->validate([
                'recorrido_url' => ['required', 'string', 'url'],
            ], [
                'recorrido_url.required' => 'La URL del recorrido en Google Maps es obligatoria.',
                'recorrido_url.url' => 'Ingrese una URL válida para el recorrido de Google Maps.',
            ]);

            $dispersion->update([
                'recorrido_url' => trim($validated['recorrido_url']),
            ]);

            $this->insertBitacora(
                $dispersion->id,
                (int) $dispersion->estatus_id,
                'Se subió evidencia de ruta'
            );

            $ordenFresh = $dispersion->fresh(self::DISPERSION_RELATIONS);
            $this->optimizeDispersionEmpleados($ordenFresh);

            return $this->respond($ordenFresh, 'Ruta actualizada correctamente.');
        }

        // tipo === 'foto_km'
        $ultimoKmGasolina = (int) DB::table('vehicles_dispersion_gasolina')
            ->where('vehicle_id', $dispersion->vehicle_id)
            ->where('id', '!=', $dispersion->id)
            ->max('km_evento');

        $ultimoKmServicios = (int) DB::table('vehicles_detalles_servicio')
            ->where('vehicle_id', $dispersion->vehicle_id)
            ->max('km_evento');

        $ultimoKm = max($ultimoKmGasolina, $ultimoKmServicios);

        $validated = $request->validate([
            'foto_km' => ['required'],
            'km_evento' => [
                'nullable',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) use ($ultimoKm) {
                    if ($value !== null && $value !== '' && $ultimoKm > 0 && (int) $value < $ultimoKm) {
                        $fail(
                            'El kilometraje ingresado (' . number_format((int) $value) . ' km) no puede ser menor al último kilometraje registrado de la unidad (' . number_format($ultimoKm) . ' km).'
                        );
                    }
                },
            ],
        ], [
            'foto_km.required' => 'La evidencia fotográfica del odómetro es obligatoria.',
            'km_evento.numeric' => 'El kilometraje debe ser un valor numérico.',
            'km_evento.min' => 'El kilometraje no puede ser negativo.',
        ]);

        $fotoInput = $request->file('foto_km') ?? $request->input('foto_km');
        $fotoKmUrl = $this->saveFotoKmToS3($fotoInput, $dispersion->id, (int) $dispersion->vehicle_id);

        if (!empty($dispersion->foto_km_url)) {
            $this->deleteFotoKmFromS3($dispersion->foto_km_url);
        }

        $kmProvided = array_key_exists('km_evento', $validated) && $validated['km_evento'] !== null && $validated['km_evento'] !== '';
        $kmEvento = $kmProvided
            ? (int) $validated['km_evento']
            : $dispersion->km_evento;

        $dispersion->update([
            'foto_km_url' => $fotoKmUrl,
            'km_evento' => $kmEvento,
            'evidencia_pendiente' => ($kmEvento === null || empty($fotoKmUrl)),
        ]);

        $comentarioKm = $kmProvided
            ? 'Se subió evidencia de kilometraje (foto del odómetro y KM: ' . number_format($kmEvento) . ' km)'
            : 'Se subió evidencia de kilometraje (foto del odómetro)';

        $this->insertBitacora(
            $dispersion->id,
            (int) $dispersion->estatus_id,
            $comentarioKm
        );

        $ordenFresh = $dispersion->fresh(self::DISPERSION_RELATIONS);
        $this->optimizeDispersionEmpleados($ordenFresh);

        return $this->respond($ordenFresh, 'Evidencia del odómetro actualizada correctamente.');
    }

    /**
     * Elimina una Solicitud de Dispersión de Gasolina y su bitácora asociada.
     */
    public function destroy($id)
    {
        $dispersion = VehiclesDispersionGasolina::findOrFail($id);
        $fotoKmUrl = $dispersion->foto_km_url;
        $ticketUrl = $dispersion->ticket_url;

        DB::transaction(function () use ($dispersion) {
            $dispersion->cargos()->delete();
            $dispersion->notificados()->delete();
            $dispersion->modificaciones()->delete();
            $dispersion->bitacora()->delete();
            $dispersion->delete();
        });

        // Borrado en S3 fuera de la transacción de BD
        if (!empty($fotoKmUrl)) {
            $this->deleteFotoKmFromS3($fotoKmUrl);
        }
        if (!empty($ticketUrl)) {
            $this->deleteFotoKmFromS3($ticketUrl);
        }

        return $this->respondSuccess();
    }

    public function insertBitacora(int $dispersion_id, int $estatus_id, ?string $comentarios)
    {
        return VehiclesGasolinaBitacora::create([
            'dispersion_id' => $dispersion_id,
            'estatus_id' => $estatus_id,
            'user_id' => auth()->user()->id,
            'comentarios' => $comentarios,
        ]);
    }

    /**
     * Comprime bytes de imagen (PNG/JPG) a JPEG y los envuelve en un PDF 1.4 mínimo (/DCTDecode).
     * Se usa solo como respaldo si un cliente externo envía una imagen sin pre-convertir a PDF.
     */
    private function convertImageBytesToCompressedPdf(string $imageBytes, int $maxDimension = 1200, int $quality = 62): ?string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return null;
        }

        $src = @imagecreatefromstring($imageBytes);
        if ($src === false) {
            return null;
        }

        try {
            $origW = imagesx($src);
            $origH = imagesy($src);
            if ($origW <= 0 || $origH <= 0) {
                return null;
            }

            $ratio = min(1.0, $maxDimension / max($origW, $origH));
            $targetW = max(1, (int) round($origW * $ratio));
            $targetH = max(1, (int) round($origH * $ratio));

            $dst = imagecreatetruecolor($targetW, $targetH);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);

            ob_start();
            imagejpeg($dst, null, $quality);
            $jpegBytes = ob_get_clean();
            imagedestroy($dst);

            if ($jpegBytes === false || $jpegBytes === '') {
                return null;
            }

            $scale = min(595.28 / $targetW, 841.89 / $targetH, 1.0);
            $pageW = number_format($targetW * $scale, 2, '.', '');
            $pageH = number_format($targetH * $scale, 2, '.', '');

            $pdf = "%PDF-1.4\n%\xFF\xFF\xFF\xFF\n";
            $offsets = [0 => 0];

            $offsets[1] = strlen($pdf);
            $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";

            $offsets[2] = strlen($pdf);
            $pdf .= "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";

            $offsets[3] = strlen($pdf);
            $pdf .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$pageW} {$pageH}] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>\nendobj\n";

            $jpegLen = strlen($jpegBytes);
            $offsets[4] = strlen($pdf);
            $pdf .= "4 0 obj\n<< /Type /XObject /Subtype /Image /Width {$targetW} /Height {$targetH} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length {$jpegLen} >>\nstream\n{$jpegBytes}\nendstream\nendobj\n";

            $contentStream = "q\n{$pageW} 0 0 {$pageH} 0 0 cm\n/Im0 Do\nQ\n";
            $contentLen = strlen($contentStream);
            $offsets[5] = strlen($pdf);
            $pdf .= "5 0 obj\n<< /Length {$contentLen} >>\nstream\n{$contentStream}endstream\nendobj\n";

            $xrefOffset = strlen($pdf);
            $pdf .= "xref\n0 6\n0000000000 65535 f \n";
            for ($i = 1; $i <= 5; $i++) {
                $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
            }
            $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

            return $pdf;
        } finally {
            imagedestroy($src);
        }
    }

    /**
     * Guarda la evidencia del kilometraje (PDF comprimido o imagen PNG/JPG) en S3 y retorna su URL pública.
     */
    private function saveFotoKmToS3(
        $fotoInput,
        int $dispersionId,
        int $vehicleId,
        string $subFolder = 'gasolina_km_temp',
        string $filePrefix = 'km_disp'
    ): string {
        $folder = "ordenes_compra/{$subFolder}/vehicle_{$vehicleId}";
        $timestamp = now()->format('Ymd_His');
        $random = Str::random(6);

        if ($fotoInput instanceof UploadedFile) {
            $ext = strtolower($fotoInput->getClientOriginalExtension() ?: '');
            $mime = strtolower($fotoInput->getMimeType() ?: '');

            // Ruta rápida: PDF ya comprimido
            if ($ext === 'pdf' || $mime === 'application/pdf') {
                $fileName = "{$filePrefix}_{$dispersionId}_{$timestamp}_{$random}.pdf";
                $filePath = "{$folder}/{$fileName}";
                Storage::disk('s3')->put($filePath, file_get_contents($fotoInput->getRealPath()), [
                    'ContentType' => 'application/pdf',
                ]);

                return Storage::disk('s3')->url($filePath);
            }

            $validExts = ['png', 'jpg', 'jpeg'];
            $validMimes = ['image/png', 'image/jpeg', 'image/jpg'];

            if (!in_array($ext, $validExts, true) && !in_array($mime, $validMimes, true)) {
                throw new \Exception('La evidencia debe estar en formato PDF, PNG o JPG.');
            }

            // Respaldo: comprimir y convertir imagen a PDF si llegó sin convertir
            $rawBytes = file_get_contents($fotoInput->getRealPath());
            $pdfBytes = $rawBytes !== false ? $this->convertImageBytesToCompressedPdf($rawBytes) : null;
            if ($pdfBytes !== null) {
                $fileName = "{$filePrefix}_{$dispersionId}_{$timestamp}_{$random}.pdf";
                $filePath = "{$folder}/{$fileName}";
                Storage::disk('s3')->put($filePath, $pdfBytes, [
                    'ContentType' => 'application/pdf',
                ]);

                return Storage::disk('s3')->url($filePath);
            }

            $finalExt = $ext === 'png' || $mime === 'image/png' ? 'png' : 'jpg';
            $fileName = "{$filePrefix}_{$dispersionId}_{$timestamp}_{$random}.{$finalExt}";
            $path = Storage::disk('s3')->putFileAs($folder, $fotoInput, $fileName);

            return Storage::disk('s3')->url($path);
        }

        if (is_string($fotoInput)) {
            // Ruta rápida: PDF base64 ya comprimido desde el frontend
            if (preg_match('/^data:application\/pdf;base64,/i', $fotoInput)) {
                $data = substr($fotoInput, strpos($fotoInput, ',') + 1);
                $decoded = base64_decode($data, true);
                if ($decoded === false || !str_starts_with($decoded, '%PDF-')) {
                    throw new \Exception('No se pudo decodificar el archivo PDF.');
                }

                $fileName = "{$filePrefix}_{$dispersionId}_{$timestamp}_{$random}.pdf";
                $filePath = "{$folder}/{$fileName}";
                Storage::disk('s3')->put($filePath, $decoded, [
                    'ContentType' => 'application/pdf',
                ]);

                return Storage::disk('s3')->url($filePath);
            }

            if (!preg_match('/^data:image\/(png|jpeg|jpg);base64,/i', $fotoInput, $matches)) {
                throw new \Exception('La evidencia debe ser un archivo válido en formato PDF, PNG o JPG.');
            }

            $subtype = strtolower($matches[1]);
            $data = substr($fotoInput, strpos($fotoInput, ',') + 1);
            $decoded = base64_decode($data);
            if ($decoded === false) {
                throw new \Exception('No se pudo decodificar la imagen.');
            }

            // Respaldo: comprimir y convertir a PDF si llegó como imagen base64
            $pdfBytes = $this->convertImageBytesToCompressedPdf($decoded);
            if ($pdfBytes !== null) {
                $fileName = "{$filePrefix}_{$dispersionId}_{$timestamp}_{$random}.pdf";
                $filePath = "{$folder}/{$fileName}";
                Storage::disk('s3')->put($filePath, $pdfBytes, [
                    'ContentType' => 'application/pdf',
                ]);

                return Storage::disk('s3')->url($filePath);
            }

            $finalExt = $subtype === 'png' ? 'png' : 'jpg';
            $fileName = "{$filePrefix}_{$dispersionId}_{$timestamp}_{$random}.{$finalExt}";
            $filePath = "{$folder}/{$fileName}";

            Storage::disk('s3')->put($filePath, $decoded);

            return Storage::disk('s3')->url($filePath);
        }

        throw new \Exception('Formato de evidencia no soportado.');
    }

    /**
     * Elimina la foto temporal del kilometraje de S3.
     */
    private function deleteFotoKmFromS3(?string $urlOrPath): void
    {
        if (empty($urlOrPath)) {
            return;
        }

        try {
            $relativePath = $urlOrPath;
            $pos = strpos($urlOrPath, 'ordenes_compra/');
            if ($pos !== false) {
                $relativePath = substr($urlOrPath, $pos);
            } elseif (str_starts_with($urlOrPath, 'http://') || str_starts_with($urlOrPath, 'https://')) {
                $relativePath = ltrim((string) parse_url($urlOrPath, PHP_URL_PATH), '/');
            } else {
                $relativePath = ltrim($urlOrPath, '/');
            }

            $relativePath = urldecode(explode('?', $relativePath)[0]);
            if (!empty($relativePath)) {
                Storage::disk('s3')->delete($relativePath);
            }
        } catch (\Throwable $e) {
            \Log::error("Error eliminando foto de kilometraje en S3 ({$urlOrPath}): " . $e->getMessage());
        }
    }

    /**
     * Autorización o rechazo de solicitud de dispersión de gasolina.
     * Al autorizar, el Director Administrativo define cuántos litros se dispersan (lts_dispersados).
     */
    public function autorizarOrdenCompra(Request $request)
    {
        $inputId = $request->input('dispersion_id') ?? $request->input('orden_servicio_id') ?? $request->input('id');
        $request->merge(['dispersion_id' => $inputId]);

        $data = $request->validate([
            'dispersion_id' => ['required', 'integer', 'exists:vehicles_dispersion_gasolina,id'],
            'autorizado' => ['required', 'boolean'],
            'lts_dispersados' => [
                Rule::requiredIf(fn() => filter_var($request->input('autorizado'), FILTER_VALIDATE_BOOLEAN) === true),
                'nullable',
                'integer',
                'min:1',
            ],
            'comentarios' => [
                Rule::requiredIf(fn() => filter_var($request->input('autorizado'), FILTER_VALIDATE_BOOLEAN) === false),
                'nullable',
                'string',
            ],
        ], [
            'dispersion_id.required' => 'La solicitud de gasolina es obligatoria',
            'dispersion_id.exists' => 'La solicitud de gasolina no existe',
            'autorizado.required' => 'La decisión de autorización es obligatoria',
            'lts_dispersados.required' => 'Debe indicar la cantidad de litros autorizados a dispersar',
            'lts_dispersados.integer' => 'Los litros autorizados deben ser un número entero',
            'lts_dispersados.min' => 'Los litros autorizados deben ser al menos 1',
            'comentarios.required' => 'El comentario es obligatorio cuando no se autoriza la solicitud',
        ]);

        DB::beginTransaction();
        try {
            $dispersion = VehiclesDispersionGasolina::with('estatus')->findOrFail($data['dispersion_id']);
            if (Str::lower(trim((string) ($dispersion->estatus?->nombre ?? ''))) === 'cancelada') {
                DB::rollBack();
                return response()->json([
                    'message' => 'No se puede autorizar o rechazar una solicitud que ha sido cancelada.',
                ], 422);
            }

            $autorizado = (bool) $data['autorizado'];
            $nombreEstatus = $autorizado ? 'Por dispersar' : 'No Autorizado';
            $estatus = $this->findServicioUnidadEstatus($nombreEstatus);
            if (!$estatus) {
                throw new \Exception("No se encontró el estatus \"{$nombreEstatus}\" para servicio-unidad.");
            }
            $estatusId = $estatus->id;

            $ltsDispersados = $autorizado
                ? (int) ($data['lts_dispersados'] ?? $dispersion->lts_solicitados)
                : null;

            $dispersion->update([
                'estatus_id' => $estatusId,
                'lts_dispersados' => $ltsDispersados,
            ]);

            $comentarioBitacora = !empty($data['comentarios'])
                ? trim($data['comentarios'])
                : ($autorizado
                    ? "Solicitud autorizada ({$ltsDispersados} Lts autorizados para dispersión)"
                    : 'Solicitud no autorizada');

            $this->insertBitacora($dispersion->id, $estatusId, $comentarioBitacora);

            DB::commit();

            // Para reactivar correos y push en cola, descomenta las siguientes líneas:
            SendGasolinaNotificationsJob::dispatch('autorizacion', $dispersion->id, [
                'autorizado' => $autorizado,
                'notify_cc' => $autorizado === true,
                'created_by_user_id' => auth()->id(),
            ])->afterCommit();

            $ordenFresh = $dispersion->fresh(self::DISPERSION_RELATIONS);
            $this->optimizeDispersionEmpleados($ordenFresh);

            return $this->respond(
                $ordenFresh,
                $autorizado
                    ? 'Solicitud de dispersión de gasolina autorizada correctamente.'
                    : 'Solicitud de dispersión de gasolina marcada como no autorizada.'
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Autorizar múltiples solicitudes de dispersión de gasolina de golpe.
     */
    public function autorizarMasivo(Request $request)
    {
        $data = $request->validate([
            'solicitudes' => ['required', 'array', 'min:1'],
            'solicitudes.*.id' => ['required', 'integer', 'exists:vehicles_dispersion_gasolina,id'],
            'solicitudes.*.lts_dispersados' => ['nullable', 'integer', 'min:1'],
            'comentarios' => ['nullable', 'string'],
        ], [
            'solicitudes.required' => 'Debe seleccionar al menos una solicitud.',
            'solicitudes.min' => 'Debe seleccionar al menos una solicitud.',
            'solicitudes.*.id.exists' => 'Una o más solicitudes no existen en el sistema.',
        ]);

        $estatus = $this->findServicioUnidadEstatus('Por dispersar');
        if (!$estatus) {
            return response()->json([
                'message' => 'No se encontró el estatus "Por dispersar" para servicio-unidad.'
            ], 500);
        }

        $estatusSolicitado = $this->findServicioUnidadEstatus('Solicitado');
        $solicitadoId = $estatusSolicitado ? (int) $estatusSolicitado->id : null;

        $estatusId = (int) $estatus->id;
        $comentarioGeneral = !empty($data['comentarios']) ? trim($data['comentarios']) : null;
        $successIds = [];

        $requestedIds = array_values(array_unique(array_map(
            fn($item) => (int) $item['id'],
            $data['solicitudes']
        )));

        DB::beginTransaction();
        try {
            $dispersionesMap = VehiclesDispersionGasolina::whereIn('id', $requestedIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $now = now();
            $userId = auth()->id();
            $bitacoraRows = [];
            $seenIds = [];

            foreach ($data['solicitudes'] as $item) {
                $dispId = (int) $item['id'];
                if (isset($seenIds[$dispId])) {
                    continue;
                }
                $seenIds[$dispId] = true;

                $dispersion = $dispersionesMap->get($dispId);
                if (!$dispersion) {
                    continue;
                }

                // Sólo autorizar solicitudes que estén en estatus Solicitado
                if ($solicitadoId && (int) $dispersion->estatus_id !== $solicitadoId) {
                    continue;
                }

                $ltsDispersados = isset($item['lts_dispersados']) && (int) $item['lts_dispersados'] > 0
                    ? (int) $item['lts_dispersados']
                    : (int) ($dispersion->lts_solicitados ?? 0);

                $dispersion->update([
                    'estatus_id' => $estatusId,
                    'lts_dispersados' => $ltsDispersados,
                ]);

                $comentarioBitacora = $comentarioGeneral
                    ?: "Solicitud autorizada de forma masiva ({$ltsDispersados} Lts autorizados para dispersión)";

                $bitacoraRows[] = [
                    'dispersion_id' => $dispersion->id,
                    'estatus_id' => $estatusId,
                    'user_id' => $userId,
                    'comentarios' => $comentarioBitacora,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $successIds[] = $dispersion->id;
            }

            if (!empty($bitacoraRows)) {
                VehiclesGasolinaBitacora::insert($bitacoraRows);
            }

            DB::commit();

            // Para reactivar correos y push en cola, descomenta las siguientes líneas:
            // if (!empty($successIds)) {
            //     SendGasolinaNotificationsJob::dispatch('autorizacion', $successIds, [
            //         'autorizado' => true,
            //         'notify_cc' => false,
            //         'created_by_user_id' => auth()->id(),
            //     ])->afterCommit();
            // }

            return $this->respond(
                ['ids_autorizados' => $successIds],
                count($successIds) . ' solicitud(es) de gasolina autorizada(s) correctamente.'
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al procesar autorizaciones masivas: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Marcar solicitud como dispersada (Coordinación de Compras).
     */
    public function marcarDispersada(int $id)
    {
        DB::beginTransaction();
        try {
            $dispersion = VehiclesDispersionGasolina::with('estatus')->findOrFail($id);
            if (Str::lower(trim((string) ($dispersion->estatus?->nombre ?? ''))) === 'cancelada') {
                DB::rollBack();
                return response()->json([
                    'message' => 'No se puede dispersar una solicitud que ha sido cancelada.',
                ], 422);
            }
            $estatusDispersada = $this->findServicioUnidadEstatus('Dispersada');
            if (!$estatusDispersada) {
                throw new \Exception('No se encontró el estatus "Dispersada" para servicio-unidad.');
            }
            $estatusId = (int) $estatusDispersada->id;

            $dispersion->update([
                'estatus_id' => $estatusId,
                'lts_dispersados' => $dispersion->lts_dispersados ?? $dispersion->lts_solicitados,
            ]);
            $this->insertBitacora($dispersion->id, $estatusId, 'La solicitud de dispersión de gasolina ha sido surtida');

            DB::commit();

            SendGasolinaNotificationsJob::dispatch('dispersada', $dispersion->id, [
                'created_by_user_id' => auth()->id(),
            ])->afterCommit();

            $ordenFresh = $dispersion->fresh(self::DISPERSION_RELATIONS);
            $this->optimizeDispersionEmpleados($ordenFresh);

            return $this->respond($ordenFresh, 'Solicitud marcada como dispersada correctamente.');
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cancela una solicitud de dispersión de gasolina.
     * - Solo puede cancelarla el empleado que la realizó (solicitado_por).
     * - Solo si aún está en estatus "Solicitado".
     * - Cambia estatus a "Cancelada" (tipo_estatus servicio_unidad / servicio-unidad),
     *   deja lts_dispersados en null y registra el movimiento en la bitácora.
     */
    public function cancelarSolicitud(Request $request, int $id)
    {
        $validated = $request->validate([
            'comentarios' => ['nullable', 'string', 'max:1000'],
        ], [
            'comentarios.max' => 'Los comentarios no pueden exceder 1000 caracteres.',
        ]);

        $user = $request->user();
        $empleado = $user?->empleado;

        $dispersion = VehiclesDispersionGasolina::with('estatus')->findOrFail($id);

        if (!$empleado || (int) $dispersion->solicitado_por !== (int) $empleado->id) {
            return $this->respondForbidden('Solo el empleado que realizó la solicitud puede cancelarla.');
        }

        $estatusActual = Str::lower(trim((string) ($dispersion->estatus?->nombre ?? '')));
        if ($estatusActual !== 'solicitado') {
            return response()->json([
                'message' => 'Solo se pueden cancelar solicitudes que aún se encuentran en estatus Solicitado.',
            ], 422);
        }

        $estatusCancelada = $this->findServicioUnidadEstatus('Cancelada');

        if (!$estatusCancelada) {
            return response()->json([
                'message' => 'No se encontró el estatus "Cancelada" para servicio_unidad / servicio-unidad.',
            ], 500);
        }

        $comentarios = trim((string) ($validated['comentarios'] ?? ''));

        $ordenFresh = DB::transaction(function () use ($dispersion, $estatusCancelada, $empleado, $comentarios) {
            $dispersion->update([
                'estatus_id' => $estatusCancelada->id,
                'lts_dispersados' => null,
            ]);

            $nombreEmpleado = trim((string) ($empleado->nombreCompleto ?? ''));
            if ($nombreEmpleado === '') {
                $nombreEmpleado = trim(($empleado->nombre ?? '') . ' ' . ($empleado->apellido_paterno ?? ''));
            }

            $comentarioBitacora = "Solicitud cancelada por {$nombreEmpleado}";
            if ($comentarios !== '') {
                $comentarioBitacora .= " — Motivo: {$comentarios}";
            }

            $this->insertBitacora(
                $dispersion->id,
                (int) $estatusCancelada->id,
                $comentarioBitacora
            );

            return $dispersion->fresh(self::DISPERSION_RELATIONS);
        });

        $this->optimizeDispersionEmpleados($ordenFresh);

        return $this->respond($ordenFresh, 'Solicitud de dispersión de gasolina cancelada correctamente.');
    }

    /**
     * Marcar varias solicitudes (manuales o automáticas) en estatus "Por dispersar" como "Dispersada" de golpe.
     * Permite especificar lts_dispersados por solicitud mediante `items: [{ id, lts_dispersados }]` o enviar `ids: [...]`.
     */
    public function dispersarMasivo(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'nullable|array',
            'ids.*' => 'required|integer|exists:vehicles_dispersion_gasolina,id',
            'items' => 'nullable|array',
            'items.*.id' => 'required|integer|exists:vehicles_dispersion_gasolina,id',
            'items.*.lts_dispersados' => 'nullable|integer|min:0',
        ]);

        $rawItems = [];
        if (!empty($validated['items']) && is_array($validated['items'])) {
            $rawItems = $validated['items'];
        } elseif (!empty($validated['ids']) && is_array($validated['ids'])) {
            $rawItems = array_map(fn($id) => ['id' => (int) $id], $validated['ids']);
        }

        if (empty($rawItems)) {
            return response()->json([
                'message' => 'Debe seleccionar al menos una solicitud para dispersar.'
            ], 422);
        }

        $estatusDispersada = $this->findServicioUnidadEstatus('Dispersada');

        if (!$estatusDispersada) {
            return response()->json([
                'message' => 'No se encontró el estatus "Dispersada" para servicio-unidad.'
            ], 422);
        }

        $estatusPorDispersar = $this->findServicioUnidadEstatus('Por dispersar');

        $estatusDispersadaId = (int) $estatusDispersada->id;
        $estatusPorDispersarId = $estatusPorDispersar ? (int) $estatusPorDispersar->id : null;

        $requestedIds = array_values(array_unique(array_filter(array_map(
            fn($item) => (int) ($item['id'] ?? 0),
            $rawItems
        ))));

        DB::beginTransaction();
        try {
            $dispersionesMap = VehiclesDispersionGasolina::whereIn('id', $requestedIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $seenIds = [];
            $successIds = [];
            $bitacoraRows = [];
            $now = now();
            $userId = auth()->id();

            foreach ($rawItems as $item) {
                $dispId = (int) ($item['id'] ?? 0);
                if (!$dispId || isset($seenIds[$dispId])) {
                    continue;
                }
                $seenIds[$dispId] = true;

                $dispersion = $dispersionesMap->get($dispId);
                if (!$dispersion) {
                    continue;
                }

                // Solo procesar solicitudes en estatus "Por dispersar"
                if ($estatusPorDispersarId && (int) $dispersion->estatus_id !== $estatusPorDispersarId) {
                    continue;
                }

                $ltsDispersados = array_key_exists('lts_dispersados', $item) && $item['lts_dispersados'] !== null && $item['lts_dispersados'] !== ''
                    ? (int) $item['lts_dispersados']
                    : (int) ($dispersion->lts_dispersados ?? $dispersion->lts_solicitados ?? 0);

                $dispersion->update([
                    'estatus_id' => $estatusDispersadaId,
                    'lts_dispersados' => $ltsDispersados,
                ]);

                $bitacoraRows[] = [
                    'dispersion_id' => $dispersion->id,
                    'estatus_id' => $estatusDispersadaId,
                    'user_id' => $userId,
                    'comentarios' => "La solicitud de dispersión de gasolina ha sido surtida (dispersión masiva - {$ltsDispersados} Lts)",
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $successIds[] = $dispersion->id;
            }

            if (empty($successIds)) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Ninguna de las solicitudes seleccionadas se encuentra en estatus "Por dispersar".'
                ], 422);
            }

            if (!empty($bitacoraRows)) {
                VehiclesGasolinaBitacora::insert($bitacoraRows);
            }

            DB::commit();

            // Para reactivar correos y push en cola, descomenta las siguientes líneas:
            // SendGasolinaNotificationsJob::dispatch('dispersada', $successIds, [
            //     'created_by_user_id' => auth()->id(),
            // ])->afterCommit();

            return $this->respond(
                ['ids_dispersados' => $successIds],
                count($successIds) . ' solicitud(es) marcada(s) como dispersada(s) correctamente.'
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al procesar dispersión masiva: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Catálogos para filtros y formulario de registro/edición de dispersión de gasolina.
     */
    public function getforms()
    {
        $vehicles = Vehicle::with(['estatus', 'marca', 'modelo', 'tipo', 'sucursal', 'departamento', 'linea', 'empleados'])
            ->orderBy('placas', 'asc')
            ->get();

        $vehicleIds = $vehicles->pluck('id');

        $maxKmsGasolina = $vehicles->isNotEmpty()
            ? DB::table('vehicles_dispersion_gasolina')
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereNotNull('km_evento')
            ->groupBy('vehicle_id')
            ->select('vehicle_id', DB::raw('MAX(km_evento) as ultimo_km'))
            ->pluck('ultimo_km', 'vehicle_id')
            : collect();

        $maxKmsServicios = $vehicles->isNotEmpty()
            ? DB::table('vehicles_detalles_servicio')
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereNotNull('km_evento')
            ->groupBy('vehicle_id')
            ->select('vehicle_id', DB::raw('MAX(km_evento) as ultimo_km'))
            ->pluck('ultimo_km', 'vehicle_id')
            : collect();

        $pendingEvidenceMap = $this->getPendingEvidenceByVehicle($vehicleIds->all());

        $nowChecklist = Carbon::now();
        $currentQuarter = (int) $nowChecklist->quarter;
        $currentYear = (int) $nowChecklist->year;

        $vehiclesWithChecklist = $vehicles->isNotEmpty()
            ? DB::table('vehicles_checklist')
            ->whereIn('vehicle_id', $vehicleIds)
            ->where('trimestre_revision', $currentQuarter)
            ->whereYear('fecha_revision', $currentYear)
            ->distinct()
            ->pluck('vehicle_id')
            ->map(fn($id) => (int) $id)
            ->flip()
            : collect();

        $vehicles->each(function ($v) use ($maxKmsGasolina, $maxKmsServicios, $pendingEvidenceMap, $vehiclesWithChecklist) {
            $kmGas = isset($maxKmsGasolina[$v->id]) ? (int) $maxKmsGasolina[$v->id] : 0;
            $kmServ = isset($maxKmsServicios[$v->id]) ? (int) $maxKmsServicios[$v->id] : 0;
            $v->ultimo_km = max($kmGas, $kmServ);
            $v->pending_evidence_dispersion = $pendingEvidenceMap[$v->id] ?? null;
            $v->checklist_trimestre_actual = isset($vehiclesWithChecklist[(int) $v->id]);
            $v->empleados->each->setAppends(['nombreCompleto', 'apellidoCompleto']);
        });

        $maxId = (int) DB::table('vehicles_dispersion_gasolina')->max('id');
        $nextId = $maxId > 0 ? $maxId + 1 : 1;

        $sucursalesCargo = CargoASucursales::with([
            'encargado',
            'deptos' => function ($q) {
                $q->with('encargado')->orderBy('nombre', 'asc');
            },
        ])->orderBy('nombre', 'asc')->get();

        $sucursalesCargo->each(function ($suc) {
            if ($suc->encargado) {
                $suc->encargado->setAppends(['nombreCompleto', 'apellidoCompleto', 'picture']);
            }
            if ($suc->deptos) {
                $suc->deptos->each(function ($dep) {
                    if ($dep->encargado) {
                        $dep->encargado->setAppends(['nombreCompleto', 'apellidoCompleto', 'picture']);
                    }
                });
            }
        });

        $deptosCargo = CargoADeptos::with(['sucursal', 'encargado'])
            ->orderBy('nombre', 'asc')
            ->get();

        $deptosCargo->each(function ($dep) {
            if ($dep->encargado) {
                $dep->encargado->setAppends(['nombreCompleto', 'apellidoCompleto', 'picture']);
            }
        });

        $bidones = Bidon::with([
            'sucursal:id,nombre',
            'departamento:id,nombre',
            'responsable:id,nombre,segundo_nombre,apellido_paterno,apellido_materno',
        ])->orderBy('bidon', 'asc')->get();

        $bidones->each(function ($b) {
            if ($b->responsable) {
                $b->responsable->setAppends(['nombreCompleto', 'apellidoCompleto']);
            }
        });

        $data = [
            'next_id' => $nextId,
            'vehicles' => $vehicles,
            'bidones' => $bidones,
            'tipos_combustible' => TipoCombustible::orderBy('nombre')->get(),
            'empleados' => Empleado::with(['departamento', 'sucursal'])
                ->whereHas('estatus', function ($q) {
                    $q->where('nombre', 'Activo');
                })->orderBy('apellido_paterno', 'asc')
                ->get()
                ->each->setAppends(['nombreCompleto', 'apellidoCompleto', 'picture']),
            'sucursales_cargo' => $sucursalesCargo,
            'deptos_cargo' => $deptosCargo,
            'estatus' => $this->getServicioUnidadEstatus(),
            'status_counts' => $this->getEstatusCounts(),
            'fecha_actual' => $nowChecklist->toDateString(),
            'trimestre_actual' => $currentQuarter,
            'anio_actual' => $currentYear,
            'documentos_checklist' => VehicleChecklistController::REQUIRED_DOCUMENTS,
        ];

        return $this->respond($data);
    }

    /**
     * Retorna, por vehicle_id, la solicitud más reciente (no rechazada, no automática)
     * que tenga evidencia pendiente (foto y/o kilometraje).
     */
    private function getPendingEvidenceByVehicle(array $vehicleIds): array
    {
        if (empty($vehicleIds)) {
            return [];
        }

        $excludedStatusIds = $this->getServicioUnidadEstatus()
            ->filter(fn($e) => in_array(Str::lower(trim((string) $e->nombre)), ['no autorizado', 'cancelada'], true))
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->all();

        $query = DB::table('vehicles_dispersion_gasolina')
            ->whereIn('vehicle_id', $vehicleIds)
            ->where('evidencia_pendiente', true)
            ->where(function ($q) {
                $q->where('is_automatica', false)
                    ->orWhereNull('is_automatica');
            });

        if (!empty($excludedStatusIds)) {
            $query->where(function ($q) use ($excludedStatusIds) {
                $q->whereNotIn('estatus_id', $excludedStatusIds)
                    ->orWhereNull('estatus_id');
            });
        }

        $rows = $query->orderByDesc('id')->get(['id', 'vehicle_id', 'km_evento', 'foto_km_url', 'created_at']);

        $map = [];
        foreach ($rows as $row) {
            $vId = (int) $row->vehicle_id;
            if (!isset($map[$vId])) {
                $map[$vId] = [
                    'id' => (int) $row->id,
                    'missing_km' => $row->km_evento === null,
                    'missing_foto' => empty($row->foto_km_url),
                    'created_at' => $row->created_at,
                ];
            }
        }

        return $map;
    }

    /**
     * Obtiene el conteo de solicitudes por estatus (Solicitado, Por dispersar, Dispersada, No Autorizado, Cancelada).
     * Consolida conteos por estatus y tipo (manuales/automáticas) en una sola consulta agregada.
     */
    private function getEstatusCounts(?array $vehicleIds = null, ?int $solicitanteId = null, ?bool $isAutomatica = null, ?int $notificadoEmpleadoId = null, ?array $myScope = null): array
    {
        $solicitado = $this->findServicioUnidadEstatus('Solicitado');
        $porDispersar = $this->findServicioUnidadEstatus('Por dispersar');
        $dispersado = $this->findServicioUnidadEstatus('Dispersada');
        $noAutorizado = $this->findServicioUnidadEstatus('No Autorizado');
        $cancelada = $this->findServicioUnidadEstatus('Cancelada');

        $query = DB::table('vehicles_dispersion_gasolina');
        if (!empty($myScope)) {
            $this->applyMyIndexScope(
                $query,
                $myScope['vehicle_ids'] ?? [],
                (int) ($myScope['empleado_id'] ?? 0),
                $myScope['user_id'] ?? null,
                $myScope['bidon_ids'] ?? []
            );
        } elseif (!empty($vehicleIds)) {
            $query->whereIn('vehicle_id', $vehicleIds);
        }
        if (!empty($solicitanteId)) {
            $query->where('solicitado_por', $solicitanteId);
        }
        if (!empty($notificadoEmpleadoId)) {
            $query->whereExists(function ($q) use ($notificadoEmpleadoId) {
                $q->select(DB::raw(1))
                    ->from('vehicles_dispersion_notificados')
                    ->whereColumn('vehicles_dispersion_notificados.dispersion_id', 'vehicles_dispersion_gasolina.id')
                    ->where('vehicles_dispersion_notificados.notificado_id', $notificadoEmpleadoId);
            });
        }

        // Una sola consulta agregada para conteos por estatus + manuales + automáticas
        $groupedRows = $query
            ->select(
                'estatus_id',
                DB::raw('COALESCE(is_automatica, 0) as is_auto'),
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('estatus_id', DB::raw('COALESCE(is_automatica, 0)'))
            ->get();

        $countsByStatus = [];
        $manualesCount = 0;
        $automaticasCount = 0;

        foreach ($groupedRows as $row) {
            $total = (int) $row->total;
            $isAuto = (bool) $row->is_auto;

            if ($isAuto) {
                $automaticasCount += $total;
            } else {
                $manualesCount += $total;
            }

            if ($isAutomatica === null || $isAuto === $isAutomatica) {
                $stId = (int) $row->estatus_id;
                $countsByStatus[$stId] = ($countsByStatus[$stId] ?? 0) + $total;
            }
        }

        $authUser = auth()->user();
        $authEmpleado = $authUser?->empleado;
        $isAdmin = $authUser && $authUser->hasRole('Admin');
        if ($isAdmin) {
            $cargoMiSucursalCount = ($vehicleIds === null && $solicitanteId === null && $notificadoEmpleadoId === null)
                ? ($manualesCount + $automaticasCount)
                : (int) DB::table('vehicles_dispersion_gasolina')->count();
        } elseif ($authEmpleado) {
            $cargoMiSucursalCount = (int) DB::table('vehicles_dispersion_notificados')
                ->where('notificado_id', $authEmpleado->id)
                ->distinct()
                ->count('dispersion_id');
        } else {
            $cargoMiSucursalCount = 0;
        }

        return [
            'solicitado' => (int) ($countsByStatus[$solicitado?->id] ?? 0),
            'por_dispersar' => (int) ($countsByStatus[$porDispersar?->id] ?? 0),
            'dispersado' => (int) ($countsByStatus[$dispersado?->id] ?? 0),
            'no_autorizado' => (int) ($countsByStatus[$noAutorizado?->id] ?? 0),
            'cancelada' => (int) ($countsByStatus[$cancelada?->id] ?? 0),
            'manuales' => $manualesCount,
            'automaticas' => $automaticasCount,
            'cargo_mi_sucursal' => $cargoMiSucursalCount,
            'solicitado_id' => $solicitado?->id,
            'por_dispersar_id' => $porDispersar?->id,
            'dispersado_id' => $dispersado?->id,
            'no_autorizado_id' => $noAutorizado?->id,
            'cancelada_id' => $cancelada?->id,
        ];
    }


    // ----------------------------------- CORREOS Y NOTIFICACIONES ---------------------

    public function mailSolicitudGasolina(int $dispersionId)
    {
        $orden = VehiclesDispersionGasolina::findOrFail($dispersionId);
        $orden->load(self::DISPERSION_RELATIONS);

        $puestosPrioridad = ['Director administrativo', 'Coordinador de compras'];

        $empleados = Empleado::with('puesto')
            ->whereHas('puesto', fn($q) => $q->whereIn('nombre', $puestosPrioridad))
            ->whereHas('estatus', fn($q) => $q->where('nombre', 'Activo'))
            ->get();

        // Garantiza el orden: primero Director Administrativo, luego Coordinador de compras
        $correosPuestos = collect($puestosPrioridad)
            ->flatMap(
                fn($puesto) => $empleados
                    ->filter(fn($emp) => optional($emp->puesto)->nombre === $puesto)
                    ->pluck('correo_institucional')
            )
            ->all();

        $correoSolicitante = optional($orden->solicitante)->correo_institucional;

        // Prioridad final: Director Admin (to) -> Coordinador de compras (cc) -> Solicitante (cc)
        $destinatarios = collect(array_merge($correosPuestos, [$correoSolicitante]))
            ->map(fn($correo) => trim((string) $correo))
            ->filter(fn($correo) => filter_var($correo, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values();

        if ($destinatarios->isNotEmpty()) {
            $mail = Mail::to($destinatarios->first());
            $cc = $destinatarios->slice(1)->all();

            if (!empty($cc)) {
                $mail->cc($cc);
            }

            $mail->send(new SendGasSolicitud($orden));
        }

        return $this->respond(true, 'Solicitud de gasolina enviada correctamente.');
    }

    public function mailNotificadosGasolina(int $dispersionId)
    {
        $orden = VehiclesDispersionGasolina::findOrFail($dispersionId);
        $orden->load(self::DISPERSION_RELATIONS);

        $correosNotificados = collect($orden->notificados ?? [])
            ->map(fn($item) => $item->notificado?->correo_institucional)
            ->filter(fn($email) => !empty($email) && is_string($email))
            ->map(fn($email) => trim($email))
            ->unique()
            ->values()
            ->all();

        if (!empty($correosNotificados)) {
            $to = array_shift($correosNotificados);
            $mail = Mail::to($to);
            if (!empty($correosNotificados)) {
                $mail->cc($correosNotificados);
            }
            $mail->send(new SendGasNotificado($orden));
        }

        return $this->respond(true, 'Notificación a empleados enviada correctamente.');
    }

    public function mailDispersionAutorizacion(int $dispersionId, bool $aut)
    {
        $orden = VehiclesDispersionGasolina::findOrFail($dispersionId);
        $orden->load(self::DISPERSION_RELATIONS);

        $correoSolicitante = trim((string) optional($orden->solicitante)->correo_institucional);

        if (!$aut) {
            if (filter_var($correoSolicitante, FILTER_VALIDATE_EMAIL)) {
                Mail::to($correoSolicitante)->send(new SendGasDispersada($orden));
            }
            return $this->respond(true, 'Autorización enviada correctamente.');
        }

        $correosCopia = Empleado::whereHas('puesto', function ($q) {
            $q->whereIn('nombre', ['Director administrativo', 'Coordinador de compras']);
        })->whereHas('estatus', function ($q) {
            $q->where('nombre', 'Activo');
        })->pluck('correo_institucional')->all();

        // prioridad: primero solicitante, luego copias. filtra nulos, vacíos, inválidos y duplicados
        $destinatarios = collect(array_merge([$correoSolicitante], $correosCopia))
            ->map(function ($correo) {
                return trim((string) $correo);
            })->filter(function ($correo) {
                return filter_var($correo, FILTER_VALIDATE_EMAIL) !== false;
            })->unique()->values();

        if ($destinatarios->isNotEmpty()) {
            $to = $destinatarios->first();
            $cc = $destinatarios->slice(1)->all();

            $mail = Mail::to($to);

            if (!empty($cc)) {
                $mail->cc($cc);
            }
            $mail->send(new SendGasAutorizacion($orden));
        }

        return $this->respond(true, 'Autorización enviada correctamente.');
    }

    /**
     * Envía correo al solicitante notificando que la gasolina ha sido dispersada (o no autorizada).
     */
    public function mailGasolinaDispersada(int $dispersionId)
    {
        $orden = VehiclesDispersionGasolina::findOrFail($dispersionId);
        $orden->load(self::DISPERSION_RELATIONS);

        $solicitante = $orden->solicitante;
        $correoSolicitante = optional($solicitante)->correo_institucional;

        if ($correoSolicitante) {
            Mail::to($correoSolicitante)->send(new SendGasDispersada($orden));
        }

        return $this->respond(true, 'Notificación de dispersión enviada al solicitante correctamente.');
    }

    private function formatDestinoLabel(VehiclesDispersionGasolina $dispersion): string
    {
        if ($dispersion->tipo_destino === 'bidon' || (empty($dispersion->vehicle_id) && !empty($dispersion->bidon_id))) {
            $nombreBidon = trim((string) ($dispersion->bidon?->bidon ?? ''));
            return $nombreBidon !== '' ? "Bidón: {$nombreBidon}" : 'Bidón';
        }

        return $dispersion->vehicle?->placas ?: 'S/P';
    }

    public function sendPushNotificacionSolicitud($dispersionId)
    {
        $dispersion = VehiclesDispersionGasolina::with(['vehicle:id,placas', 'bidon:id,bidon,etiqueta'])->findOrFail($dispersionId);

        $dirAdmin = Empleado::with('user')->whereHas('puesto', function ($q) {
            $q->where('nombre', 'Director administrativo');
        })->whereHas('estatus', function ($q) {
            $q->where('nombre', 'Activo');
        })->first();

        $coordCompras = Empleado::with('user')->whereHas('puesto', function ($q) {
            $q->where('nombre', 'Coordinador de compras');
        })->whereHas('estatus', function ($q) {
            $q->where('nombre', 'Activo');
        })->first();

        $users = collect([
            $dirAdmin?->user,
            $coordCompras?->user,
        ])->filter()->unique('id');

        if ($users->isEmpty()) {
            return;
        }

        $createdBy = $dispersion->solicitante?->user?->id;
        $destinoLabel = $this->formatDestinoLabel($dispersion);
        $lts = (int) ($dispersion->lts_solicitados ?? 0);

        NotificationService::sendMany(
            users: $users,
            payload: [
                'created_by' => $createdBy,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Nueva solicitud de gasolina',
                'body' => "Se ha generado una nueva solicitud de dispersión de gasolina (#{$dispersion->id} — {$destinoLabel}, {$lts} Lts).",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    /**
     * Envía notificación push a los encargados de sucursal cargo, deptos cargo y demás notificados
     * para que estén enterados y puedan registrar su Vo.Bo.
     */
    public function sendPushNotificacionNotificados(int $dispersionId, ?int $createdByUserId = null)
    {
        $dispersion = VehiclesDispersionGasolina::with([
            'vehicle:id,placas',
            'bidon:id,bidon,etiqueta',
            'solicitante:id,user_id',
            'notificados.notificado.user',
        ])->findOrFail($dispersionId);

        $users = collect($dispersion->notificados ?? [])
            ->map(fn($item) => $item->notificado?->user)
            ->filter()
            ->unique('id')
            ->values();

        if ($users->isEmpty()) {
            return;
        }

        $destinoLabel = $this->formatDestinoLabel($dispersion);
        $lts = (int) ($dispersion->lts_solicitados ?? 0);
        $createdBy = $createdByUserId ?? $dispersion->solicitante?->user?->id ?? $dispersion->registrado_por;

        NotificationService::sendMany(
            users: $users,
            payload: [
                'created_by' => $createdBy,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Cargo de gasolina a tu Sucursal/Depto',
                'body' => "Solicitud #{$dispersion->id} ({$destinoLabel}, {$lts} Lts) con cargo a tu sucursal/departamento. Ingresa para registrar tu Vo.Bo. (Enterado).",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                    'tab' => 'cargo_mi_sucursal',
                ],
            ]
        );
    }

    public function sendPushNotificacionAutorizacion($dispersionId, ?int $createdByUserId = null)
    {
        $dispersion = VehiclesDispersionGasolina::with(['vehicle:id,placas', 'bidon:id,bidon,etiqueta'])->findOrFail($dispersionId);
        $solicitante = $dispersion->solicitante?->user;
        if (!$solicitante) {
            return;
        }

        $destinoLabel = $this->formatDestinoLabel($dispersion);
        $userId = $createdByUserId ?? auth()->id() ?? $dispersion->registrado_por;
        NotificationService::send(
            user: $solicitante,
            payload: [
                'created_by' => $userId,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Actualización en el estatus de la Solicitud de Gasolina',
                'body' => "Se ha actualizado el estatus de la solicitud de dispersión de gasolina #{$dispersion->id} ({$destinoLabel}). Ingresa para más información.",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    public function sendPushNotificacionToCC($dispersionId, ?int $createdByUserId = null)
    {
        $dispersion = VehiclesDispersionGasolina::with(['vehicle:id,placas', 'bidon:id,bidon,etiqueta'])->findOrFail($dispersionId);
        $userId = $createdByUserId ?? auth()->id() ?? $dispersion->registrado_por;
        $coordCompras = Empleado::whereHas('puesto', function ($q) {
            $q->where('nombre', 'Coordinador de compras');
        })->whereHas('estatus', function ($q) {
            $q->where('nombre', 'Activo');
        })->first();

        $coordUser = $coordCompras?->user;
        if (!$coordUser) {
            return;
        }

        $destinoLabel = $this->formatDestinoLabel($dispersion);
        NotificationService::send(
            user: $coordUser,
            payload: [
                'created_by' => $userId,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Nueva Dispersión de Gasolina autorizada',
                'body' => "Se ha autorizado la dispersión de gasolina #{$dispersion->id} ({$destinoLabel}). Ingresa para dar seguimiento a la dispersión.",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    public function sendPushNotificacionDispersada($dispersionId, ?int $createdByUserId = null)
    {
        $dispersion = VehiclesDispersionGasolina::with(['vehicle:id,placas', 'bidon:id,bidon,etiqueta'])->findOrFail($dispersionId);
        $userId = $createdByUserId ?? auth()->id() ?? $dispersion->registrado_por;
        $solicitante = $dispersion->solicitante?->user;
        if (!$solicitante) {
            return;
        }

        $destinoLabel = $this->formatDestinoLabel($dispersion);
        NotificationService::send(
            user: $solicitante,
            payload: [
                'created_by' => $userId,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Dispersión de gasolina dispersada',
                'body' => "Se ha dispersado tu carga de gasolina #{$dispersion->id} ({$destinoLabel}). Ingresa para más detalles.",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    /**
     * Envía correo al Coordinador de compras cuando se solicita una modificación (Ruta / Usuario Final).
     */
    public function mailModificacionGasolina(int $dispersionId, string $grupoUuid)
    {
        $orden = VehiclesDispersionGasolina::with(self::DISPERSION_RELATIONS)->findOrFail($dispersionId);
        $this->optimizeDispersionEmpleados($orden);

        $modificaciones = collect($orden->modificaciones ?? [])
            ->where('grupo_uuid', $grupoUuid)
            ->values();

        if ($modificaciones->isEmpty()) {
            return $this->respond(false, 'No se encontraron modificaciones para notificar.');
        }

        $correosCoord = Empleado::whereHas('puesto', function ($q) {
            $q->where('nombre', 'Coordinador de compras');
        })->whereHas('estatus', function ($q) {
            $q->where('nombre', 'Activo');
        })->pluck('correo_institucional')
            ->map(fn($correo) => trim((string) $correo))
            ->filter(fn($correo) => filter_var($correo, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();

        if (!empty($correosCoord)) {
            $solicitanteMod = $modificaciones->first()?->solicitante;
            $to = array_shift($correosCoord);
            $mail = Mail::to($to);
            if (!empty($correosCoord)) {
                $mail->cc($correosCoord);
            }
            $mail->send(new SendGasModificacion($orden, $modificaciones, $solicitanteMod));
        }

        return $this->respond(true, 'Notificación de modificación enviada al Coordinador de compras.');
    }

    /**
     * Envía push notification al Coordinador de compras cuando se solicita una modificación.
     */
    public function sendPushNotificacionModificacion(int $dispersionId, string $grupoUuid, ?int $createdByUserId = null)
    {
        $dispersion = VehiclesDispersionGasolina::with(['vehicle', 'bidon', 'modificaciones.solicitante'])->findOrFail($dispersionId);

        $coordUsers = Empleado::with('user')
            ->whereHas('puesto', function ($q) {
                $q->where('nombre', 'Coordinador de compras');
            })
            ->whereHas('estatus', function ($q) {
                $q->where('nombre', 'Activo');
            })
            ->get()
            ->map(fn($emp) => $emp->user)
            ->filter()
            ->unique('id');

        if ($coordUsers->isEmpty()) {
            return;
        }

        $mods = collect($dispersion->modificaciones ?? [])
            ->where('grupo_uuid', $grupoUuid)
            ->values();

        $camposTexto = $mods
            ->map(fn($m) => $m->campo === 'recorrido_url' ? 'Ruta' : 'Usuario Final')
            ->unique()
            ->implode(' y ');

        $placas = $this->formatDestinoLabel($dispersion);
        $userId = $createdByUserId ?? auth()->id() ?? $dispersion->registrado_por;

        NotificationService::sendMany(
            users: $coordUsers,
            payload: [
                'created_by' => $userId,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Solicitud de modificación de gasolina',
                'body' => "Se solicitó modificación ({$camposTexto}) en la solicitud #{$dispersion->id} ({$placas}). Pendiente de autorización.",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    /**
     * Lista las unidades configuradas para dispersión automática semanal.
     */
    public function getAutomaticas()
    {
        $items = VehiclesDispersionAutomatica::with([
            'vehicle.estatus',
            'vehicle.marca',
            'vehicle.modelo',
            'vehicle.tipo',
            'vehicle.sucursal',
            'vehicle.departamento',
            'vehicle.linea',
        ])
            ->orderBy('id', 'asc')
            ->get();

        return $this->respond($items);
    }

    /**
     * Sincroniza la configuración de unidades y litros para dispersión automática semanal.
     */
    public function saveAutomaticas(Request $request)
    {
        $data = $request->validate([
            'items' => ['present', 'array'],
            'items.*.vehicle_id' => ['required', 'integer', 'distinct', 'exists:vehicles,id'],
            'items.*.lts_cargar' => ['required', 'integer', 'min:0'],
        ], [
            'items.present' => 'La lista de unidades es obligatoria.',
            'items.array' => 'El formato de unidades es inválido.',
            'items.*.vehicle_id.required' => 'Cada fila debe tener una unidad seleccionada.',
            'items.*.vehicle_id.distinct' => 'No puede repetir la misma unidad en la configuración.',
            'items.*.vehicle_id.exists' => 'Una de las unidades seleccionadas no existe.',
            'items.*.lts_cargar.required' => 'Debe indicar los litros a cargar para cada unidad.',
            'items.*.lts_cargar.integer' => 'Los litros a cargar deben ser un número entero.',
            'items.*.lts_cargar.min' => 'Los litros a cargar deben ser 0 o mayor.',
        ]);

        $items = collect($data['items']);

        DB::transaction(function () use ($items) {
            $vehicleIds = $items->pluck('vehicle_id')->map(fn($id) => (int) $id)->all();

            if (empty($vehicleIds)) {
                VehiclesDispersionAutomatica::query()->delete();
            } else {
                VehiclesDispersionAutomatica::whereNotIn('vehicle_id', $vehicleIds)->delete();
            }

            foreach ($items as $item) {
                VehiclesDispersionAutomatica::updateOrCreate(
                    ['vehicle_id' => (int) $item['vehicle_id']],
                    ['lts_cargar' => (int) $item['lts_cargar']]
                );
            }
        });

        $saved = VehiclesDispersionAutomatica::with([
            'vehicle.estatus',
            'vehicle.marca',
            'vehicle.modelo',
            'vehicle.tipo',
            'vehicle.sucursal',
            'vehicle.departamento',
            'vehicle.linea',
        ])
            ->orderBy('id', 'asc')
            ->get();

        return $this->respond($saved, 'Configuración de dispersión automática guardada correctamente.');
    }

    /**
     * Exporta reporte en Excel de las dispersiones y rutas registradas filtradas por:
     * esta_semana, semana_anterior o rango de fechas personalizado.
     */
    public function exportExcel(Request $request)
    {
        $filters = $request->all();
        $periodo = $request->input('periodo', 'esta_semana');
        $now = Carbon::now('America/Mexico_City');

        if ($periodo === 'esta_semana') {
            $start = $now->copy()->startOfWeek(Carbon::MONDAY);
            $end = $now->copy()->endOfWeek(Carbon::SUNDAY);
            $filters['fecha_desde'] = $start->toDateString();
            $filters['fecha_hasta'] = $end->toDateString();
            $periodoLabel = 'Esta Semana (' . $start->format('d/m/Y') . ' al ' . $end->format('d/m/Y') . ')';
        } elseif ($periodo === 'semana_anterior') {
            $start = $now->copy()->subWeek()->startOfWeek(Carbon::MONDAY);
            $end = $now->copy()->subWeek()->endOfWeek(Carbon::SUNDAY);
            $filters['fecha_desde'] = $start->toDateString();
            $filters['fecha_hasta'] = $end->toDateString();
            $periodoLabel = 'Semana Anterior (' . $start->format('d/m/Y') . ' al ' . $end->format('d/m/Y') . ')';
        } else {
            $desde = $request->input('fecha_desde');
            $hasta = $request->input('fecha_hasta');
            $filters['fecha_desde'] = $desde;
            $filters['fecha_hasta'] = $hasta;
            $desdeFmt = $desde ? Carbon::parse($desde)->format('d/m/Y') : 'Inicio';
            $hastaFmt = $hasta ? Carbon::parse($hasta)->format('d/m/Y') : 'Hoy';
            $periodoLabel = "Rango de Fechas ({$desdeFmt} al {$hastaFmt})";
        }

        $tipoSolicitud = $request->input('tipo_solicitud', 'ambas');
        if ($tipoSolicitud === 'manuales') {
            $filters['is_automatica'] = false;
            $tipoLabel = 'Solo Manuales';
            $fileSuffix = 'Manuales';
        } elseif ($tipoSolicitud === 'automaticas') {
            $filters['is_automatica'] = true;
            $tipoLabel = 'Solo Automáticas';
            $fileSuffix = 'Automaticas';
        } else {
            unset($filters['is_automatica']);
            $tipoLabel = 'Automáticas y Manuales';
            $fileSuffix = 'Todas';
        }

        $periodoLabel .= "   |   Tipo: {$tipoLabel}";

        if ($request->has('estatus_ids')) {
            $rawEstatusIds = $request->input('estatus_ids', []);
            $estatusIds = is_array($rawEstatusIds)
                ? array_values(array_unique(array_filter(array_map('intval', $rawEstatusIds))))
                : [];
            if (empty($estatusIds)) {
                return response()->json([
                    'message' => 'Debe seleccionar al menos un estatus para exportar.'
                ], 422);
            }
            $filters['estatus_id'] = $estatusIds;

            $selectedStatusNames = Estatus::whereIn('id', $estatusIds)
                ->pluck('nombre')
                ->all();
            if (!empty($selectedStatusNames)) {
                $periodoLabel .= '   |   Estatus: ' . implode(', ', $selectedStatusNames);
            }
        }

        if (filter_var($request->input('only_my_unit', false), FILTER_VALIDATE_BOOLEAN)) {
            $empleado = $request->user()?->empleado;
            if ($empleado) {
                unset($filters['vehicle_ids']);
                $filters['solicitado_por'] = $empleado->id;
            }
        }

        $query = VehiclesDispersionGasolina::filter($filters)
            ->with(self::DISPERSION_RELATIONS);

        $this->applyDispersionOrdering($query, $filters);

        $ordenes = $query->get();

        $this->optimizeDispersionEmpleados($ordenes);

        $exporter = new GasolinaDispersionExport($ordenes, $periodoLabel);
        $rawXlsx = $exporter->generateRawXlsx();

        $dateStr = $now->format('Y-m-d');

        return $this->respond([
            'file_name' => "Reporte_Dispersiones_Gasolina_{$fileSuffix}_{$dateStr}.xlsx",
            'file_base64' => base64_encode($rawXlsx),
            'total_registros' => $ordenes->count(),
        ]);
    }
}
