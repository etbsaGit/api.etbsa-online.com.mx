<?php

namespace App\Http\Controllers\Api;

use App\Exports\GasolinaDispersionExport;
use App\Models\Vehicle;
use App\Models\Empleado;
use App\Models\Estatus;
use App\Models\CargoADeptos;
use App\Models\CargoASucursales;
use App\Models\VehiclesDispersionAutomatica;
use App\Models\VehiclesDispersionCargos;
use App\Models\VehiclesDispersionGasolina;
use App\Models\VehiclesDispersionNotificados;
use App\Models\VehiclesGasolinaBitacora;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Http\Controllers\ApiController;
use App\Http\Requests\OrdenCompra\Vehicle\OCGasolinaVehicleRequest;
use App\Mail\OrdenesCompra\Vehicles\SendGasAutorizacion;
use App\Mail\OrdenesCompra\Vehicles\SendGasDispersada;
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
        'solicitante.sucursal',
        'solicitante.departamento',
        'registrador.empleado',
        'cargos.sucursalCargo',
        'cargos.deptoCargo',
        'estatus',
        'bitacora.user.empleado',
        'bitacora.estatus',
        'notificados.notificado',
    ];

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
            $closedStatusIds = Estatus::where('tipo_estatus', 'servicio-unidad')
                ->whereIn('nombre', ['Dispersada', 'No Autorizado'])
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
     * Lista paginada de Dispersiones de Gasolina realizadas por el usuario/empleado autenticado.
     */
    public function myIndex(Request $request)
    {
        $user = $request->user();
        $empleado = $user?->empleado;

        $vehicleIds = [];
        if ($empleado) {
            $vehicleIds = $empleado->vehicles()->pluck('vehicles.id')->toArray();
            if ($empleado->vehicle_id && !in_array((int) $empleado->vehicle_id, array_map('intval', $vehicleIds), true)) {
                $vehicleIds[] = (int) $empleado->vehicle_id;
            }
        }

        if (!$empleado) {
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
                    'automaticas' => 0,
                ],
            ]);
        }

        $filters = $request->all();
        if (!empty($filters['vehicle_id'])) {
            $filters['vehicle_id'] = (int) $filters['vehicle_id'];
        } else {
            unset($filters['vehicle_id']);
        }
        unset($filters['vehicle_ids']);
        $filters['solicitado_por'] = $empleado->id;

        $query = VehiclesDispersionGasolina::filter($filters)
            ->with(self::DISPERSION_RELATIONS);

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

            $assignedVehicles = Vehicle::with(['estatus', 'marca', 'modelo', 'tipo', 'sucursal', 'departamento', 'linea'])
                ->whereIn('id', $vehicleIds)
                ->get()
                ->map(function ($v) use ($maxKmsGasolina, $maxKmsServicios) {
                    $kmGas = isset($maxKmsGasolina[$v->id]) ? (int) $maxKmsGasolina[$v->id] : 0;
                    $kmServ = isset($maxKmsServicios[$v->id]) ? (int) $maxKmsServicios[$v->id] : 0;
                    $v->ultimo_km = max($kmGas, $kmServ);
                    return $v;
                });
        }

        $isAutomaticaFilter = isset($filters['is_automatica'])
            && $filters['is_automatica'] !== ''
            && $filters['is_automatica'] !== null
            ? filter_var($filters['is_automatica'], FILTER_VALIDATE_BOOLEAN)
            : null;

        $response = $ordenes->toArray();
        $response['assigned_vehicle'] = $assignedVehicles->first();
        $response['assigned_vehicles'] = $assignedVehicles;
        $response['status_counts'] = $this->getEstatusCounts(null, $empleado->id, $isAutomaticaFilter);

        return $this->respond($response);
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
            $solicitante = Empleado::with('sucursal')->find($solicitadoPor);
            $sucNombre = trim((string) ($solicitante?->sucursal?->nombre ?? ''));
            if ($sucNombre !== '') {
                $targetNorm = Str::lower(Str::ascii($sucNombre));
                $matchedSuc = CargoASucursales::whereNotNull('encargado_id')
                    ->get()
                    ->first(function ($suc) use ($targetNorm) {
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
        DB::beginTransaction();

        try {
            $validated = $request->validated();

            $estatus = Estatus::where('nombre', 'Solicitado')->where('tipo_estatus', 'servicio-unidad')->first();
            if (!$estatus) {
                throw new \Exception('No se encontró el estatus "Solicitado" para el tipo de estatus servicio-unidad.');
            }
            $estatus_id = $estatus->id;

            $solicitadoPor = $validated['solicitado_por'] ?? auth()->user()?->empleado?->id ?? null;

            $dispersion = VehiclesDispersionGasolina::create([
                'vehicle_id' => $validated['vehicle_id'],
                'solicitado_por' => $solicitadoPor,
                'registrado_por' => auth()->id(),
                'lts_solicitados' => (int) $validated['lts_solicitados'],
                'lts_dispersados' => isset($validated['lts_dispersados']) ? (int) $validated['lts_dispersados'] : null,
                'km_evento' => (int) $validated['km_evento'],
                'fecha_requerida' => $validated['fecha_requerida'],
                'recorrido_url' => $validated['recorrido_url'] ?? null,
                'notas' => $validated['notas'] ?? 'Dispersión de gasolina para unidad',
                'estatus_id' => $estatus_id,
                'is_automatica' => false,
            ]);

            $cargos = $validated['cargos'] ?? [];
            foreach ($cargos as $cargo) {
                VehiclesDispersionCargos::create([
                    'dispersion_id' => $dispersion->id,
                    'sucursal_id' => (int) $cargo['sucursal_id'],
                    'depto_id' => !empty($cargo['depto_id']) ? (int) $cargo['depto_id'] : null,
                    'porcentaje' => count($cargos) === 1 ? 100.0 : round((float) $cargo['porcentaje'], 2),
                ]);
            }

            $fotoInput = $request->file('foto_km') ?? $request->input('foto_km');
            if (!empty($fotoInput)) {
                $fotoKmUrl = $this->saveFotoKmToS3($fotoInput, $dispersion->id, (int) $validated['vehicle_id']);
                $dispersion->update(['foto_km_url' => $fotoKmUrl]);
            }

            $manualNotificados = !empty($validated['notificados_ids']) && is_array($validated['notificados_ids'])
                ? $validated['notificados_ids']
                : [];
            $autoNotificados = $this->resolveAutoNotificadosIds($cargos, $solicitadoPor ? (int) $solicitadoPor : null);
            $uniqueNotificados = array_values(array_unique(array_filter(array_map(
                'intval',
                array_merge($autoNotificados, $manualNotificados)
            ))));

            foreach ($uniqueNotificados as $notificadoId) {
                VehiclesDispersionNotificados::create([
                    'dispersion_id' => $dispersion->id,
                    'notificado_id' => $notificadoId,
                ]);
            }

            $bitacora = $this->insertBitacora($dispersion->id, $estatus_id, 'Solicitud de dispersión de gasolina creada');
            if (!$bitacora) {
                throw new \Exception('Error al insertar la bitácora');
            }

            DB::commit();

            $dispersionId = $dispersion->id;
            dispatch(function () use ($dispersionId) {
                try {
                    // $this->mailSolicitudGasolina($dispersionId);
                    // $this->mailNotificadosGasolina($dispersionId);
                    // $this->sendPushNotificacionSolicitud($dispersionId);
                } catch (\Throwable $e) {
                    \Log::error("Error enviando correo de gasolina para solicitud #{$dispersionId}: " . $e->getMessage());
                }
            })->afterResponse();

            $orden = $dispersion->load(self::DISPERSION_RELATIONS);
            $this->optimizeDispersionEmpleados($orden);

            return $this->respondCreated($orden);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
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
        $dispersion = VehiclesDispersionGasolina::findOrFail($id);
        $validated = $request->validated();

        $orden = DB::transaction(function () use ($request, $dispersion, $validated) {
            $fotoKmUrl = $dispersion->foto_km_url;
            $fotoInput = $request->file('foto_km') ?? $request->input('foto_km');
            $removeFoto = filter_var($request->input('remove_foto_km', false), FILTER_VALIDATE_BOOLEAN);

            if (!empty($fotoInput)) {
                $this->deleteFotoKmFromS3($dispersion->foto_km_url);
                $fotoKmUrl = $this->saveFotoKmToS3($fotoInput, $dispersion->id, (int) $validated['vehicle_id']);
            } elseif ($removeFoto && !empty($dispersion->foto_km_url)) {
                $this->deleteFotoKmFromS3($dispersion->foto_km_url);
                $fotoKmUrl = null;
            }

            $dispersion->update([
                'vehicle_id' => $validated['vehicle_id'],
                'solicitado_por' => $validated['solicitado_por'] ?? $dispersion->solicitado_por,
                'lts_solicitados' => (int) $validated['lts_solicitados'],
                'lts_dispersados' => array_key_exists('lts_dispersados', $validated) && $validated['lts_dispersados'] !== null
                    ? (int) $validated['lts_dispersados']
                    : $dispersion->lts_dispersados,
                'km_evento' => (int) $validated['km_evento'],
                'foto_km_url' => $fotoKmUrl,
                'fecha_requerida' => $validated['fecha_requerida'] ?? $dispersion->fecha_requerida,
                'recorrido_url' => array_key_exists('recorrido_url', $validated)
                    ? $validated['recorrido_url']
                    : $dispersion->recorrido_url,
                'notas' => $validated['notas'] ?? $dispersion->notas,
            ]);

            if (array_key_exists('cargos', $validated) && is_array($validated['cargos'])) {
                $dispersion->cargos()->delete();
                $cargos = $validated['cargos'];
                foreach ($cargos as $cargo) {
                    VehiclesDispersionCargos::create([
                        'dispersion_id' => $dispersion->id,
                        'sucursal_id' => (int) $cargo['sucursal_id'],
                        'depto_id' => !empty($cargo['depto_id']) ? (int) $cargo['depto_id'] : null,
                        'porcentaje' => count($cargos) === 1 ? 100.0 : round((float) $cargo['porcentaje'], 2),
                    ]);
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

            $dispersion->notificados()->delete();
            $uniqueNotificados = array_values(array_unique(array_filter(array_map(
                'intval',
                array_merge($autoNotificados, $manualNotificados)
            ))));
            foreach ($uniqueNotificados as $notificadoId) {
                VehiclesDispersionNotificados::create([
                    'dispersion_id' => $dispersion->id,
                    'notificado_id' => $notificadoId,
                ]);
            }

            $bitacora = $this->insertBitacora(
                $dispersion->id,
                $validated['estatus_id'] ?? $dispersion->estatus_id,
                'Solicitud de dispersión de gasolina actualizada'
            );
            if (!$bitacora) {
                throw new \Exception('Error al insertar la bitácora');
            }

            return $dispersion->load(self::DISPERSION_RELATIONS);
        });

        $this->optimizeDispersionEmpleados($orden);

        return $this->respond($orden);
    }

    /**
     * Elimina una Solicitud de Dispersión de Gasolina y su bitácora asociada.
     */
    public function destroy($id)
    {
        $dispersion = VehiclesDispersionGasolina::findOrFail($id);

        DB::transaction(function () use ($dispersion) {
            if (!empty($dispersion->foto_km_url)) {
                $this->deleteFotoKmFromS3($dispersion->foto_km_url);
            }
            $dispersion->cargos()->delete();
            $dispersion->notificados()->delete();
            $dispersion->bitacora()->delete();
            $dispersion->delete();
        });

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
     * Guarda la foto temporal del kilometraje (PNG o JPG) en S3 y retorna su URL pública.
     */
    private function saveFotoKmToS3($fotoInput, int $dispersionId, int $vehicleId): string
    {
        $folder = "ordenes_compra/gasolina_km_temp/vehicle_{$vehicleId}";
        $timestamp = now()->format('Ymd_His');
        $random = Str::random(6);

        if ($fotoInput instanceof UploadedFile) {
            $ext = strtolower($fotoInput->getClientOriginalExtension() ?: '');
            $mime = strtolower($fotoInput->getMimeType() ?: '');
            $validExts = ['png', 'jpg', 'jpeg'];
            $validMimes = ['image/png', 'image/jpeg', 'image/jpg'];

            if (!in_array($ext, $validExts, true) && !in_array($mime, $validMimes, true)) {
                throw new \Exception('La foto del kilometraje solo puede estar en formato PNG o JPG.');
            }

            $finalExt = $ext === 'png' || $mime === 'image/png' ? 'png' : 'jpg';
            $fileName = "km_disp_{$dispersionId}_{$timestamp}_{$random}.{$finalExt}";
            $path = Storage::disk('s3')->putFileAs($folder, $fotoInput, $fileName);

            return Storage::disk('s3')->url($path);
        }

        if (is_string($fotoInput)) {
            if (!preg_match('/^data:image\/(png|jpeg|jpg);base64,/i', $fotoInput, $matches)) {
                throw new \Exception('La foto del kilometraje debe ser una imagen válida en formato PNG o JPG.');
            }

            $subtype = strtolower($matches[1]);
            $finalExt = $subtype === 'png' ? 'png' : 'jpg';

            $data = substr($fotoInput, strpos($fotoInput, ',') + 1);
            $decoded = base64_decode($data);
            if ($decoded === false) {
                throw new \Exception('No se pudo decodificar la imagen del kilometraje.');
            }

            $fileName = "km_disp_{$dispersionId}_{$timestamp}_{$random}.{$finalExt}";
            $filePath = "{$folder}/{$fileName}";

            Storage::disk('s3')->put($filePath, $decoded);

            return Storage::disk('s3')->url($filePath);
        }

        throw new \Exception('Formato de imagen de kilometraje no soportado.');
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
            if (!empty($relativePath) && Storage::disk('s3')->exists($relativePath)) {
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
            $dispersion = VehiclesDispersionGasolina::findOrFail($data['dispersion_id']);

            $autorizado = (bool) $data['autorizado'];
            $nombreEstatus = $autorizado ? 'Por dispersar' : 'No Autorizado';
            $estatus = Estatus::where('nombre', $nombreEstatus)->where('tipo_estatus', 'servicio-unidad')->first();
            if (!$estatus) {
                throw new \Exception("No se encontró el estatus \"{$nombreEstatus}\" para servicio-unidad.");
            }
            $estatusId = $estatus->id;

            $ltsDispersados = $autorizado
                ? (int) ($data['lts_dispersados'] ?? $dispersion->lts_solicitados)
                : null;

            $oldFotoUrl = $dispersion->foto_km_url;

            $dispersion->update([
                'estatus_id' => $estatusId,
                'lts_dispersados' => $ltsDispersados,
                'foto_km_url' => null,
            ]);

            if (!empty($oldFotoUrl)) {
                $this->deleteFotoKmFromS3($oldFotoUrl);
            }

            $comentarioBitacora = !empty($data['comentarios'])
                ? trim($data['comentarios'])
                : ($autorizado
                    ? "Solicitud autorizada ({$ltsDispersados} Lts autorizados para dispersión)"
                    : 'Solicitud no autorizada');

            $this->insertBitacora($dispersion->id, $estatusId, $comentarioBitacora);

            DB::commit();

            $dispersionId = $dispersion->id;
            dispatch(function () use ($dispersionId, $autorizado) {
                try {
                    // $this->mailDispersionAutorizacion($dispersionId, $autorizado);
                    // $this->sendPushNotificacionAutorizacion($dispersionId);
                    if ($autorizado === true) {
                        // $this->sendPushNotificacionToCC($dispersionId);
                    }
                } catch (\Throwable $e) {
                    \Log::error("Error enviando correo de autorización de gasolina #{$dispersionId}: " . $e->getMessage());
                }
            })->afterResponse();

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

        $estatus = Estatus::where('nombre', 'Por dispersar')->where('tipo_estatus', 'servicio-unidad')->first();
        if (!$estatus) {
            return response()->json([
                'message' => 'No se encontró el estatus "Por dispersar" para servicio-unidad.'
            ], 500);
        }

        $estatusSolicitado = Estatus::where('nombre', 'Solicitado')->where('tipo_estatus', 'servicio-unidad')->first();
        $solicitadoId = $estatusSolicitado ? (int) $estatusSolicitado->id : null;

        $estatusId = $estatus->id;
        $comentarioGeneral = !empty($data['comentarios']) ? trim($data['comentarios']) : null;
        $successIds = [];

        DB::beginTransaction();
        try {
            foreach ($data['solicitudes'] as $item) {
                $dispersion = VehiclesDispersionGasolina::find($item['id']);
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

                $oldFotoUrl = $dispersion->foto_km_url;

                $dispersion->update([
                    'estatus_id' => $estatusId,
                    'lts_dispersados' => $ltsDispersados,
                    'foto_km_url' => null,
                ]);

                if (!empty($oldFotoUrl)) {
                    $this->deleteFotoKmFromS3($oldFotoUrl);
                }

                $comentarioBitacora = $comentarioGeneral
                    ?: "Solicitud autorizada de forma masiva ({$ltsDispersados} Lts autorizados para dispersión)";

                $this->insertBitacora($dispersion->id, $estatusId, $comentarioBitacora);
                $successIds[] = $dispersion->id;
            }

            DB::commit();

            // Despachar correos de notificación en background
            foreach ($successIds as $dispId) {
                dispatch(function () use ($dispId) {
                    try {
                        // $this->mailDispersionAutorizacion($dispId, true);
                        // $this->sendPushNotificacionAutorizacion($dispId);
                    } catch (\Throwable $e) {
                        \Log::error("Error enviando correo de autorización masiva de gasolina #{$dispId}: " . $e->getMessage());
                    }
                })->afterResponse();
            }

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
            $dispersion = VehiclesDispersionGasolina::findOrFail($id);
            $estatusId = Estatus::where('nombre', 'Dispersada')->where('tipo_estatus', 'servicio-unidad')->first()->id;

            $dispersion->update([
                'estatus_id' => $estatusId,
                'lts_dispersados' => $dispersion->lts_dispersados ?? $dispersion->lts_solicitados,
            ]);
            $this->insertBitacora($dispersion->id, $estatusId, 'La solicitud de dispersión de gasolina ha sido surtida');

            DB::commit();

            $dispersionId = $dispersion->id;
            dispatch(function () use ($dispersionId) {
                try {
                    // $this->mailGasolinaDispersada($dispersionId);
                    // $this->sendPushNotificacionDispersada($dispersionId);
                } catch (\Throwable $e) {
                    \Log::error("Error enviando correo de gasolina dispersada #{$dispersionId}: " . $e->getMessage());
                }
            })->afterResponse();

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

        $estatusDispersada = Estatus::where('nombre', 'Dispersada')
            ->where('tipo_estatus', 'servicio-unidad')
            ->first();

        if (!$estatusDispersada) {
            return response()->json([
                'message' => 'No se encontró el estatus "Dispersada" para servicio-unidad.'
            ], 422);
        }

        $estatusPorDispersar = Estatus::where('nombre', 'Por dispersar')
            ->where('tipo_estatus', 'servicio-unidad')
            ->first();

        $estatusDispersadaId = (int) $estatusDispersada->id;
        $estatusPorDispersarId = $estatusPorDispersar ? (int) $estatusPorDispersar->id : null;

        DB::beginTransaction();
        try {
            $seenIds = [];
            $successIds = [];

            foreach ($rawItems as $item) {
                $dispId = (int) ($item['id'] ?? 0);
                if (!$dispId || isset($seenIds[$dispId])) {
                    continue;
                }
                $seenIds[$dispId] = true;

                $dispersion = VehiclesDispersionGasolina::find($dispId);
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

                $this->insertBitacora(
                    $dispersion->id,
                    $estatusDispersadaId,
                    "La solicitud de dispersión de gasolina ha sido surtida (dispersión masiva - {$ltsDispersados} Lts)"
                );
                $successIds[] = $dispersion->id;
            }

            if (empty($successIds)) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Ninguna de las solicitudes seleccionadas se encuentra en estatus "Por dispersar".'
                ], 422);
            }

            DB::commit();

            foreach ($successIds as $dispId) {
                dispatch(function () use ($dispId) {
                    try {
                        // $this->mailGasolinaDispersada($dispId);
                        // $this->sendPushNotificacionDispersada($dispId);
                    } catch (\Throwable $e) {
                        \Log::error("Error enviando correo de dispersión masiva de gasolina #{$dispId}: " . $e->getMessage());
                    }
                })->afterResponse();
            }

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

        $vehicles->each(function ($v) use ($maxKmsGasolina, $maxKmsServicios) {
            $kmGas = isset($maxKmsGasolina[$v->id]) ? (int) $maxKmsGasolina[$v->id] : 0;
            $kmServ = isset($maxKmsServicios[$v->id]) ? (int) $maxKmsServicios[$v->id] : 0;
            $v->ultimo_km = max($kmGas, $kmServ);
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

        $data = [
            'next_id' => $nextId,
            'vehicles' => $vehicles,
            'empleados' => Empleado::with(['departamento', 'sucursal'])
                ->whereHas('estatus', function ($q) {
                    $q->where('nombre', 'Activo');
                })->orderBy('apellido_paterno', 'asc')
                ->get()
                ->each->setAppends(['nombreCompleto', 'apellidoCompleto', 'picture']),
            'sucursales_cargo' => $sucursalesCargo,
            'deptos_cargo' => $deptosCargo,
            'estatus' => Estatus::where('tipo_estatus', 'servicio-unidad')->get(),
            'status_counts' => $this->getEstatusCounts(),
        ];

        return $this->respond($data);
    }

    /**
     * Obtiene el conteo de solicitudes por estatus (Solicitado, Por dispersar, Dispersada, No Autorizado).
     */
    private function getEstatusCounts(?array $vehicleIds = null, ?int $solicitanteId = null, ?bool $isAutomatica = null): array
    {
        $estatusList = Estatus::where('tipo_estatus', 'servicio-unidad')->get();
        $solicitado = $estatusList->firstWhere('nombre', 'Solicitado');
        $porDispersar = $estatusList->firstWhere('nombre', 'Por dispersar');
        $dispersado = $estatusList->firstWhere('nombre', 'Dispersada');
        $noAutorizado = $estatusList->firstWhere('nombre', 'No Autorizado');

        $query = VehiclesDispersionGasolina::query();
        if (!empty($vehicleIds)) {
            $query->whereIn('vehicle_id', $vehicleIds);
        }
        if (!empty($solicitanteId)) {
            $query->where('solicitado_por', $solicitanteId);
        }

        $statusQuery = clone $query;
        if ($isAutomatica !== null) {
            $statusQuery->where('is_automatica', $isAutomatica);
        }

        $countsByStatus = $statusQuery
            ->whereIn('estatus_id', $estatusList->pluck('id'))
            ->groupBy('estatus_id')
            ->select('estatus_id', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'estatus_id');

        $manualesCount = (clone $query)
            ->where('is_automatica', false)
            ->count();

        $automaticasCount = (clone $query)
            ->where('is_automatica', true)
            ->count();

        return [
            'solicitado' => (int) ($countsByStatus[$solicitado?->id] ?? 0),
            'por_dispersar' => (int) ($countsByStatus[$porDispersar?->id] ?? 0),
            'dispersado' => (int) ($countsByStatus[$dispersado?->id] ?? 0),
            'no_autorizado' => (int) ($countsByStatus[$noAutorizado?->id] ?? 0),
            'manuales' => (int) $manualesCount,
            'automaticas' => (int) $automaticasCount,
            'solicitado_id' => $solicitado?->id,
            'por_dispersar_id' => $porDispersar?->id,
            'dispersado_id' => $dispersado?->id,
            'no_autorizado_id' => $noAutorizado?->id,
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

    public function sendPushNotificacionSolicitud($dispersionId)
    {
        $dispersion = VehiclesDispersionGasolina::findOrFail($dispersionId);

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

        NotificationService::sendMany(
            users: $users,
            payload: [
                'created_by' => $createdBy,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Nueva solicitud de gasolina',
                'body' => "Se ha generado una nueva solicitud de dispersión de gasolina.",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    public function sendPushNotificacionAutorizacion($dispersionId)
    {
        $dispersion = VehiclesDispersionGasolina::findOrFail($dispersionId);
        $solicitante = $dispersion->solicitante?->user;
        if (!$solicitante) {
            return;
        }

        $userId = auth()->id() ?? $dispersion->registrado_por;
        NotificationService::send(
            user: $solicitante,
            payload: [
                'created_by' => $userId,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Actualización en el estatus de la Solicitud de Gasolina',
                'body' => "Se ha actualizado el estatus de la solicitud de dispersión de gasolina. Ingresa para más información.",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    public function sendPushNotificacionToCC($dispersionId)
    {
        $dispersion = VehiclesDispersionGasolina::findOrFail($dispersionId);
        $userId = auth()->id() ?? $dispersion->registrado_por;
        $coordCompras = Empleado::whereHas('puesto', function ($q) {
            $q->where('nombre', 'Coordinador de compras');
        })->whereHas('estatus', function ($q) {
            $q->where('nombre', 'Activo');
        })->first();

        $coordUser = $coordCompras?->user;
        if (!$coordUser) {
            return;
        }

        NotificationService::send(
            user: $coordUser,
            payload: [
                'created_by' => $userId,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Nueva Dispersión de Gasolina autorizada',
                'body' => "Se ha autorizado una dispersión de gasolina. Ingresa para dar seguimiento a la dispersión.",
                'data' => [
                    'type' => 'gasolina',
                    'resource' => $dispersion->id,
                ],
            ]
        );
    }

    public function sendPushNotificacionDispersada($dispersionId)
    {
        $dispersion = VehiclesDispersionGasolina::findOrFail($dispersionId);
        $userId = auth()->id() ?? $dispersion->registrado_por;
        $solicitante = $dispersion->solicitante?->user;
        if (!$solicitante) {
            return;
        }

        NotificationService::send(
            user: $solicitante,
            payload: [
                'created_by' => $userId,
                'module' => 'gasolina',
                'type' => 'gasolina',
                'title' => 'Dispersión de gasolina autorizada',
                'body' => "Se ha dispersado tu carga de gasolina. Ingresa para más detalles.",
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
