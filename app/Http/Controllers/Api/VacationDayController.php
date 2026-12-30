<?php

namespace App\Http\Controllers\Api;

use Barryvdh\DomPDF\Facade\Pdf as DomPdf;
use PDF;
use Carbon\Carbon;
use App\Models\Puesto;
use App\Models\Festivo;
use App\Models\Empleado;
use App\Models\Sucursal;
use App\Models\VacationDay;
use App\Models\Departamento;
use Illuminate\Http\Request;
use App\Mail\VacationOnMailable;
use App\Mail\VacationOffMailable;
use App\Mail\VacationStoreMailable;
use App\Mail\VacationUpdateMailable;
use App\Mail\VacationDeleteMailable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\EmployeeVacationExport;
use App\Http\Controllers\ApiController;
use App\Http\Requests\VacationDay\VacationDayRequest;
use App\Exports\EmployeeVacationExportXls;
use App\Exports\FlexibleVacationExport;
use App\Services\NotificationService;

class VacationDayController extends ApiController
{
    /**
     * Display a listing of the resource.
     */
    // public function index(Request $request)
    // {
    //     $filters = $request->all();
    //     $user = Auth::user();

    //     $query = VacationDay::query();

    //     // mostrar eliminados
    //     if(($filters['validated'] ?? null) === 'deleted'){
    //         $query->onlyTrashed();
    //     }else{
    //         $query->whereNull('deleted_at');
    //     }

    //     if ($user->hasRole('RRHH')) {
    //         $vacations = VacationDay::filter($filters)
    //             ->with(['empleado.vehicle', 'sucursal', 'puesto', 'cubre_rel', 'departamento', 'validateBy.empleado'])
    //             ->orderBy('validated', 'asc') // Ordenar por ID de forma descendente
    //             ->orderBy('fecha_inicio', 'desc')
    //             ->paginate(10);
    //     } else {
    //         // Obtiene el arreglo de empleados subordinados
    //         $empleados = $this->getAllSubordinates($user->empleado);

    //         // Si $empleados es un arreglo de objetos o instancias de modelo, extrae los IDs
    //         $empleadoIds = collect($empleados)->pluck('id')->toArray();

    //         // Filtra las VacationDay únicamente de los empleados en el arreglo
    //         $vacations = VacationDay::filter($filters)
    //             ->whereIn('empleado_id', $empleadoIds)
    //             ->with(['empleado', 'sucursal', 'puesto', 'cubre_rel', 'departamento', 'validateBy.empleado'])
    //             ->orderBy('validated', 'asc')
    //             ->orderBy('fecha_inicio', 'desc')
    //             ->paginate(10);
    //     }

    //     return $this->respond($vacations);
    // }

    public function index(Request $request)
    {
        $filters = $request->all();
        $user = Auth::user();

        $deleted = $filters['deleted'] ?? false;

        unset($filters['deleted']);

        $query = VacationDay::withTrashed();

        if ($deleted) {
            $query->onlyTrashed();
        } else {
            $query->withoutTrashed();
        }

        $query->filter($filters)
            ->with([
                'empleado.vehicle',
                'sucursal',
                'puesto',
                'cubre_rel',
                'departamento',
                'validateBy.empleado'
            ])
            ->orderBy('validated', 'asc')
            ->orderBy('fecha_inicio', 'desc');

        if (!$user->hasRole('RRHH')) {

            $empleados = $this->getAllSubordinates($user->empleado);

            $empleadoIds = collect($empleados)
                ->pluck('id')
                ->toArray();

            $query->whereIn('empleado_id', $empleadoIds);
        }

        $vacations = $query->paginate(10);

        return $this->respond($vacations);
    }

    public function myIndex(Request $request)
    {
        $filters = $request->all();
        $user = Auth::user();

        if ($user->empleado) {
            $filters['empleado_id'] = $user->empleado->id;
        }

        $vacations = VacationDay::filter($filters)
            ->with(['empleado.vehicle', 'sucursal', 'puesto', 'cubre_rel', 'departamento', 'validateBy.empleado'])
            ->orderBy('validated', 'asc') // Ordenar por ID de forma descendente
            ->orderBy('fecha_inicio', 'desc')
            ->paginate(10);

        return $this->respond($vacations);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(VacationDayRequest $request)
    {
        $vacation = VacationDay::create($request->validated());
        $user = Auth::user();
        if (!$user->hasRole('Admin')) {
            $this->sendNotify($vacation->id, 'post');
            $this->sendAppNotify($vacation->id, 'post');
        }
        return $this->respondCreated($vacation);
    }

    public function storeOnly(VacationDayRequest $request)
    {
        $vacation = VacationDay::create($request->validated());

        return $this->respondCreated($vacation);
    }

    /**
     * Display the specified resource.
     */
    public function show(VacationDay $vacationDay)
    {
        return $this->respond($vacationDay->load('empleado.vehicle', 'puesto', 'sucursal', 'cubre_rel', 'departamento', 'validateBy.empleado'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(VacationDayRequest $request, VacationDay $vacationDay)
    {
        $vacationDay->update($request->validated());
        $user = Auth::user();
        if (!$user->hasRole('Admin')) {
            $this->sendNotify($vacationDay->id, 'put');
            $this->sendAppNotify($vacationDay->id, 'put');
        }
        return $this->respond($vacationDay);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(VacationDay $vacationDay)
    {
        $user = Auth::user();
        if (!$user->hasRole('Admin')) {
            $this->sendNotify($vacationDay->id, 'delete');
        }
        $vacationDay->delete();
        return $this->respondSuccess();
    }

    public function getforms($year)
    {
        $user = Auth::user();
        $empleado = $user->empleado;

        if ($user->hasRole('RRHH')) {
            $empleados = Empleado::where('estatus_id', 5)
                ->with('vehicle', 'jefe_directo', 'notificar', 'sucursal', 'puesto', 'departamento',)
                ->orderBy('apellido_paterno')
                ->get();
        } else {
            $empleados = $this->getAllSubordinates($empleado);
        }

        if ($empleado && !$user->hasRole('RRHH')) {
            $empleadosAll = Empleado::where('estatus_id', 5)
                ->with('vehicle', 'jefe_directo', 'notificar', 'sucursal', 'puesto', 'departamento')
                ->where('sucursal_id', $empleado->sucursal_id)
                ->orderBy('apellido_paterno')
                ->get();
        } else {
            $empleadosAll = $empleados;
        }

        $fechas = Festivo::whereYear('fecha', $year)
            ->orWhereYear('fecha', $year - 1)
            ->orWhereYear('fecha', $year + 1)
            ->pluck('fecha')
            ->toArray();

        $data = [
            'empleados' => $empleados,
            'puestos' => Puesto::all(),
            'sucursales' => Sucursal::all(),
            'departamentos' => Departamento::all(),
            'festivos' => $fechas,
            'empleadosAll' => $empleadosAll,
        ];

        return $this->respond($data);
    }

    public function getReportOptions()
    {
        $sucursales = DB::table((new Sucursal())->getTable())
            ->select('id', 'nombre')
            ->orderBy('nombre')
            ->get();

        $departamentos = DB::table((new Departamento())->getTable())
            ->select('id', 'nombre')
            ->orderBy('nombre')
            ->get();

        $empleados = DB::table((new Empleado())->getTable())
            ->where('estatus_id', 5)
            ->select(
                'id',
                'nombre',
                'segundo_nombre',
                'apellido_paterno',
                'apellido_materno',
                'sucursal_id',
                'departamento_id'
            )
            ->orderBy('apellido_paterno')
            ->orderBy('apellido_materno')
            ->orderBy('nombre')
            ->get()
            ->map(function ($emp) {
                $nombres = trim(implode(' ', array_filter([$emp->nombre, $emp->segundo_nombre])));
                $apellidos = trim(implode(' ', array_filter([$emp->apellido_paterno, $emp->apellido_materno])));

                return [
                    'id' => $emp->id,
                    'nombreCompleto' => trim("$nombres $apellidos"),
                    'apellidoCompleto' => trim("$apellidos $nombres"),
                    'sucursal_id' => $emp->sucursal_id,
                    'departamento_id' => $emp->departamento_id,
                ];
            });

        return $this->respond([
            'sucursales' => $sucursales,
            'departamentos' => $departamentos,
            'empleados' => $empleados,
        ]);
    }

    private function getAllSubordinates($employee)
    {
        $subordinates = $employee->empleado()->get();

        $allSubordinates = collect();
        foreach ($subordinates as $subordinate) {
            $allSubordinates->push($subordinate);
            $allSubordinates = $allSubordinates->merge($this->getAllSubordinates($subordinate));
        }
        return $allSubordinates;
    }


    private function sendAppNotify($vacationDayId, $method)
    {
        $vacationDay = VacationDay::find($vacationDayId);
        $solicitante = $vacationDay->empleado;
        $jefe = $vacationDay->empleado->jefe_directo;
        $mensaje = "";

        if ($method === "post") {
            $mensaje = $solicitante->nombreCompleto . " ha solicitado vacaciones. Ingresa para ver los detalles y autorizar.";
        } else if ($method === "put") {
            $mensaje = $solicitante->nombreCompleto . " ha actualizado su solicitud de vacaciones. Ingresa para ver los detalles y autorizar.";
        }

        NotificationService::send(
            user: $jefe->user,
            payload: [
                'created_by' => $solicitante->user->id,
                'module' => 'vacaciones ',
                'type' => 'solicitud.vacaciones',
                'title' => 'Solicitud de Vacaciones',
                'body' => $mensaje,
                'data' => [
                    'type' => 'vacaciones',
                    // 'resource' => ,
                ],
            ]
        );
    }
    private function sendNotify($vacationDayId, $method)
    {
        $vacationDay = VacationDay::find($vacationDayId);

        $date_start = Carbon::parse($vacationDay->fecha_inicio);
        $last_month = $date_start->copy()->subMonth(); //fecha_inicio - un mes
        $next_month = $date_start->copy()->addMonth(); //fehca_inicio + un mes

        //vacaciones pasadas(fecha_inicio - un mes)
        $vacaciones_pasadas = VacationDay::where('empleado_id', $vacationDay->empleado_id)
            ->where('fecha_inicio', '>=', $last_month)
            ->where('fecha_inicio', '<', $date_start)
            ->where('id', '!=', $vacationDay->id)
            ->get();

        //vacaciones futuras(fecha_inicio + un mes)
        $vacaciones_futuras = VacationDay::where('empleado_id', $vacationDay->empleado_id)
            ->where('fecha_inicio', '>', $date_start)
            ->where('fecha_inicio', '<=', $next_month)
            ->where('id', '!=', $vacationDay->id)
            ->get();

        $rh = Empleado::where('puesto_id', Puesto::where('nombre', 'Gerente corporativo')->value('id'))
            ->where('departamento_id', Departamento::where('nombre', 'Recursos Humanos')->value('id'))
            ->first();

        $dg = Empleado::where('puesto_id', Puesto::where('nombre', 'Director general')->value('id'))->first();
        $da = Empleado::where('puesto_id', Puesto::where('nombre', 'Director administrativo')->value('id'))->first();

        $solicitante = $vacationDay->empleado;
        $jefe = $vacationDay->empleado->jefe_directo;
        $not = $vacationDay->empleado->notificar;
        $cubre_rel = $vacationDay->cubre_rel;

        // $correo_pruebas = 'munozchristian@etbsa.com.mx';
        $correos = [
            'rh' => $rh?->correo_institucional, // Usa null safe operator si $rh puede ser null
            'solicitante' => $solicitante->correo_institucional,
            'jefe' => $jefe ? $jefe->correo_institucional : null, // Verifica si $jefe es null
            'notificar' => $not ? $not->correo_institucional : null,
            'cubre_rel' => $cubre_rel ? $cubre_rel->correo_institucional : null,
        ];

        // Si el jefe es DG, agregar también DA, y viceversa
        if ($jefe && $jefe->id === $dg?->id) {
            $correos['da'] = $da?->correo_institucional;
        } elseif ($jefe && $jefe->id === $da?->id) {
            $correos['dg'] = $dg?->correo_institucional;
        }

        if ($method == 'post') {
            foreach ($correos as $to_email) {
                if ($to_email) {
                    Mail::to($to_email)->send(new VacationStoreMailable(
                        $vacationDay->load('empleado', 'puesto', 'sucursal', 'cubre_rel'),
                        $vacaciones_pasadas,
                        $vacaciones_futuras
                    ));
                }
            }
        } else if ($method == 'put') {
            foreach ($correos as $to_email) {
                if ($to_email) {
                    Mail::to($to_email)->send(new VacationUpdateMailable(
                        $vacationDay->load('empleado', 'puesto', 'sucursal', 'cubre_rel'),
                        $vacaciones_pasadas,
                        $vacaciones_futuras
                    ));
                }
            }
        } else if ($method == 'delete') {
            foreach ($correos as $to_email) {
                if ($to_email) {
                    Mail::to($to_email)->send(new VacationDeleteMailable(
                        $vacationDay->load('empleado', 'puesto', 'sucursal', 'cubre_rel'),
                        $vacaciones_pasadas,
                        $vacaciones_futuras
                    ));
                }
            }
        }
    }

    public function sendValidatedOnAppNotify($vacationDayId)
    {
        $vacationDay = VacationDay::find($vacationDayId);
        $solicitante = $vacationDay->empleado;
        $validateBy = $vacationDay->validateBy; //user 
        NotificationService::send(
            user: $solicitante->user,
            payload: [
                'created_by' => $validateBy->id,
                'module' => 'vacaciones ',
                'type' => 'solicitud.vacaciones',
                'title' => 'Solicitud de Vacaciones',
                'body' => "Se ha aceptado tu solicitud de vacaciones. Ingresa para revisar el estatus",
                'data' => [
                    'type' => 'vacaciones',
                    // 'resource' => ,
                ],
            ]
        );
    }

    public function setValidatedOn(VacationDay $vacationDay)
    {
        $user = Auth::user();
        $vacationDay->validate_by = $user->id;
        $vacationDay->validated = 1;
        $vacationDay->save();

        $rh = Empleado::where('puesto_id', Puesto::where('nombre', 'Gerente corporativo')->value('id'))
            ->where('departamento_id', Departamento::where('nombre', 'Recursos Humanos')->value('id'))
            ->first();

        $dg = Empleado::where('puesto_id', Puesto::where('nombre', 'Director general')->value('id'))->first();
        $da = Empleado::where('puesto_id', Puesto::where('nombre', 'Director administrativo')->value('id'))->first();

        $solicitante = $vacationDay->empleado;
        $jefe = $vacationDay->empleado->jefe_directo;
        $not = $vacationDay->empleado->notificar;
        $qc = $vacationDay->cubre_rel;
        $cc = Empleado::where('puesto_id', Puesto::where('nombre', 'Coordinador de compras')->value('id'))->first();

        // $correo_pruebas = 'munozchristian@etbsa.com.mx';
        $correos = [
            'rh' => $rh?->correo_institucional, // Usa null safe operator si $rh puede ser null
            'solicitante' => $solicitante->correo_institucional,
            'jefe' => $jefe ? $jefe->correo_institucional : null, // Verifica si $jefe es null
            'notificar' => $not ? $not->correo_institucional : null,
            'qc' => $qc
                ? $qc->correo_institucional
                : null,
        ];

        if ($vacationDay->vehiculo_utilitario) {
            $correos['cc'] = $cc?->correo_institucional; // Agregar correo si $cc no es null
        }

        if ($jefe && $jefe->id === $dg?->id) {
            $correos['da'] = $da?->correo_institucional;
        } elseif ($jefe && $jefe->id === $da?->id) {
            $correos['dg'] = $dg?->correo_institucional;
        }

        foreach ($correos as $to_email) {
            if ($to_email) {
                Mail::to($to_email)->send(new VacationOnMailable($vacationDay->load('empleado', 'puesto', 'sucursal', 'validateBy.empleado')));
            }
        }

        // mandar push noti a app
        $solicitanteApp = $vacationDay->empleado;
        $validateByApp = $vacationDay->validateBy; //user 
        NotificationService::send(
            user: $solicitanteApp->user,
            payload: [
                'created_by' => $validateByApp->id,
                'module' => 'vacaciones',
                'type' => 'solicitud.vacaciones',
                'title' => 'Solicitud de Vacaciones',
                'body' => "Se ha aceptado tu solicitud de vacaciones. Ingresa para revisar el estatus",
                'data' => [
                    'type' => 'vacaciones',
                    // 'resource' => ,
                ],
            ]
        );

        return $this->respondSuccess();
    }

    public function setValidatedOff(VacationDay $vacationDay)
    {
        $user = Auth::user();
        $vacationDay->validate_by = $user->id;
        $vacationDay->validated = 0;
        $vacationDay->save();

        $rh = Empleado::where('puesto_id', Puesto::where('nombre', 'Gerente corporativo')->value('id'))
            ->where('departamento_id', Departamento::where('nombre', 'Recursos Humanos')->value('id'))
            ->first();

        $dg = Empleado::where('puesto_id', Puesto::where('nombre', 'Director general')->value('id'))->first();
        $da = Empleado::where('puesto_id', Puesto::where('nombre', 'Director administrativo')->value('id'))->first();

        $solicitante = $vacationDay->empleado;
        $jefe = $vacationDay->empleado->jefe_directo;
        $not = $vacationDay->empleado->notificar;
        $cc = Empleado::where('puesto_id', Puesto::where('nombre', 'Coordinador de compras')->value('id'))->first();

        // $correo_pruebas = 'munozchristian@etbsa.com.mx';
        $correos = [
            'rh' => $rh?->correo_institucional, // Usa null safe operator si $rh puede ser null
            'solicitante' => $solicitante->correo_institucional,
            'jefe' => $jefe ? $jefe->correo_institucional : null, // Verifica si $jefe es null
            'notificar' => $not ? $not->correo_institucional : null,

        ];

        if ($vacationDay->vehiculo_utilitario) {
            $correos['cc'] = $cc?->correo_institucional; // Agregar correo si $cc no es null
        }

        if ($jefe && $jefe->id === $dg?->id) {
            $correos['da'] = $da?->correo_institucional;
        } elseif ($jefe && $jefe->id === $da?->id) {
            $correos['dg'] = $dg?->correo_institucional;
        }

        foreach ($correos as $to_email) {
            if ($to_email) {
                Mail::to($to_email)->send(new VacationOffMailable($vacationDay->load('empleado', 'puesto', 'sucursal', 'validateBy.empleado')));
            }
        }

        // mandar push noti a app
        $solicitanteApp = $vacationDay->empleado;
        $validateByApp = $vacationDay->validateBy; //user 
        NotificationService::send(
            user: $solicitanteApp->user,
            payload: [
                'created_by' => $validateByApp->id,
                'module' => 'vacaciones',
                'type' => 'solicitud.vacaciones',
                'title' => 'Solicitud de Vacaciones',
                'body' => "Se ha rechazado tu solicitud de vacaciones. Ingresa para revisar el estatus",
                'data' => [
                    'type' => 'vacaciones',
                    // 'resource' => ,
                ],
            ]
        );

        return $this->respondSuccess();
    }

    public function getVacationCalendar(Request $request, $date)
    {
        $filters = $request->all();
        $user = Auth::user();
        $empleado = $user->empleado;

        // Obtener el ID de la sucursal "Corporativo"
        $corporativo = Sucursal::where('nombre', 'Corporativo')->first();
        $sucursalCorporativo = $corporativo ? $corporativo->id : null;

        // Convertir la fecha en un objeto Carbon
        $parsedDate = Carbon::parse($date);
        $month = $parsedDate->month;
        $year = $parsedDate->year;

        // Construcción de la consulta base con filtro de fecha
        $vacationDaysQuery = VacationDay::filter($filters)
            ->with('empleado')
            ->where('validated', 1)
            ->where(function ($query) use ($month, $year) {
                $query->whereMonth('fecha_inicio', $month)->whereYear('fecha_inicio', $year)
                    ->orWhereMonth('fecha_termino', $month)->whereYear('fecha_termino', $year);
            });

        // Si no hay empleado autenticado, traer todas las vacaciones
        if (!$empleado && $user->hasRole('Admin')) {
            return $this->respond($vacationDaysQuery->get());
        }

        $sucursalEmpleado = $empleado->sucursal_id;

        // Si el empleado pertenece a "Corporativo", traer todas las vacaciones
        if ($sucursalEmpleado === $sucursalCorporativo || $user->hasRole('GPS')) {
            return $this->respond($vacationDaysQuery->get());
        }

        // Si el empleado pertenece a otra sucursal, filtrar por su sucursal y la del corporativo
        $vacationDaysQuery->whereHas('empleado', function ($query) use ($sucursalEmpleado, $sucursalCorporativo) {
            $query->where('sucursal_id', $sucursalEmpleado);
            if ($sucursalCorporativo) {
                $query->orWhere('sucursal_id', $sucursalCorporativo);
            }
        });

        return $this->respond($vacationDaysQuery->get());
    }

    public function getReport(Request $request)
    {
        $start = $request->start;
        $end = $request->end;
        $sucursal_id = $request->sucursal_id;

        // Validación: start no puede ser después de end
        if (Carbon::parse($start)->gt(Carbon::parse($end))) {
            return $this->respond([
                'error' => 'La fecha de inicio no puede ser posterior a la fecha de término.'
            ], 422);
        }

        // Obtener festivos como array asegurando formato DATE
        $festivos = Festivo::pluck('fecha')->map(fn($date) => Carbon::parse($date)->toDateString())->toArray();

        $employees = Empleado::where('sucursal_id', $sucursal_id)
            ->whereHas('vacationDays', function ($query) use ($start, $end, $festivos) {
                $query->where('validated', 1)
                    ->where(function ($q) use ($start, $end) {
                        $q->whereBetween('fecha_inicio', [$start, $end])
                            ->orWhereBetween('fecha_termino', [$start, $end])
                            ->orWhere(function ($q) use ($start, $end) {
                                $q->where('fecha_inicio', '<=', $start)
                                    ->where('fecha_termino', '>=', $end);
                            });
                    })
                    ->whereNotIn('fecha_inicio', $festivos) // Excluir festivos
                    ->whereNotIn('fecha_termino', $festivos) // Excluir festivos
                    ->whereRaw("DAYOFWEEK(fecha_inicio) != 1") // Excluir domingos
                    ->whereRaw("DAYOFWEEK(fecha_termino) != 1"); // Excluir domingos
            })
            ->with(['vacationDays' => function ($query) use ($start, $end, $festivos) {
                $query->where('validated', 1)
                    ->where(function ($q) use ($start, $end) {
                        $q->whereBetween('fecha_inicio', [$start, $end])
                            ->orWhereBetween('fecha_termino', [$start, $end])
                            ->orWhere(function ($q) use ($start, $end) {
                                $q->where('fecha_inicio', '<=', $start)
                                    ->where('fecha_termino', '>=', $end);
                            });
                    })
                    ->whereNotIn('fecha_inicio', $festivos) // Excluir festivos
                    ->whereNotIn('fecha_termino', $festivos) // Excluir festivos
                    ->whereRaw("DAYOFWEEK(fecha_inicio) != 1") // Excluir domingos
                    ->whereRaw("DAYOFWEEK(fecha_termino) != 1") // Excluir domingos
                    ->select('empleado_id', 'fecha_inicio', 'fecha_termino');
            }])
            ->with('sucursal')
            ->get();

        // Agregar vacationDetails con los días específicos
        $employees->transform(function ($employee) use ($start, $end, $festivos) {
            $vacationDays = [];

            foreach ($employee->vacationDays as $vacation) {
                $periodStart = Carbon::parse($vacation->fecha_inicio);
                $periodEnd = Carbon::parse($vacation->fecha_termino);

                if ($periodEnd->lt($start) || $periodStart->gt($end)) {
                    continue; // Si las vacaciones están fuera del rango, omitirlas
                }

                // Limitar los días generados al rango solicitado
                $currentDate = $periodStart->copy();
                $finalDate = $periodEnd->copy();

                while ($currentDate->lte($finalDate)) {
                    // Excluir domingos y festivos
                    if (
                        $currentDate->gte($start) && $currentDate->lte($end) &&
                        !in_array($currentDate->toDateString(), $festivos) &&
                        $currentDate->dayOfWeek !== Carbon::SUNDAY
                    ) {
                        $vacationDays[] = $currentDate->toDateString();
                    }
                    $currentDate->addDay();
                }
            }

            $employee->vacationDetails = array_values(array_unique($vacationDays)); // Evita duplicados
            return $employee;
        });

        return $this->respond($employees);
    }

    public function exportReport(Request $request)
    {
        $start = $request->start;
        $end = $request->end;
        $sucursal_id = $request->sucursal_id;

        if (Carbon::parse($start)->gt(Carbon::parse($end))) {
            return $this->respond([
                'error' => 'La fecha de inicio no puede ser posterior a la fecha de término.'
            ], 422);
        }

        $export = new EmployeeVacationExport($start, $end, $sucursal_id);

        // Obtener los datos para verificar si están vacíos
        $data = $export->collection();

        // Verificar si no hay datos para exportar
        if ($data->isEmpty()) {
            return $this->respond(['error' => 'No hay datos para exportar.']);
        }

        // Exportar el archivo en formato XLSX con los filtros aplicados
        $fileContent = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);

        // Convertir el contenido del archivo a Base64
        $base64 = base64_encode($fileContent);

        // Devolver la respuesta con el archivo en Base64
        return $this->respond([
            'file_name' => Sucursal::find($sucursal_id)->nombre,
            'file_base64' => $base64,
        ]);
    }

    public function getEmployeeReport(Request $request)
    {
        $start = Carbon::parse($request->start);
        $end = Carbon::parse($request->end);
        $empleado_id = $request->empleado_id;

        if ($start->gt($end)) {
            return $this->respond([
                'error' => 'La fecha de inicio no puede ser posterior a la fecha de término.'
            ], 422);
        }

        // Obtener festivos en formato string (Y-m-d)
        $festivos = Festivo::pluck('fecha')->map(fn($date) => Carbon::parse($date)->toDateString())->toArray();

        // Obtener el empleado con vacaciones validadas dentro del periodo
        $employee = Empleado::where('id', $empleado_id)
            ->whereHas('vacationDays', function ($query) use ($start, $end) {
                $query->where('validated', 1)
                    ->where(function ($q) use ($start, $end) {
                        $q->whereBetween('fecha_inicio', [$start, $end])
                            ->orWhereBetween('fecha_termino', [$start, $end])
                            ->orWhere(function ($q) use ($start, $end) {
                                $q->where('fecha_inicio', '<=', $start)
                                    ->where('fecha_termino', '>=', $end);
                            });
                    });
            })
            ->with(['vacationDays' => function ($query) use ($start, $end) {
                $query->where('validated', 1)
                    ->where(function ($q) use ($start, $end) {
                        $q->whereBetween('fecha_inicio', [$start, $end])
                            ->orWhereBetween('fecha_termino', [$start, $end])
                            ->orWhere(function ($q) use ($start, $end) {
                                $q->where('fecha_inicio', '<=', $start)
                                    ->where('fecha_termino', '>=', $end);
                            });
                    })
                    ->select('empleado_id', 'fecha_inicio', 'fecha_termino');
            }])
            ->with('sucursal')
            ->first();

        if (!$employee) {
            return $this->respond(['error' => 'Empleado no encontrado o sin vacaciones registradas en este periodo.'], 404);
        }

        // Generar días de vacaciones válidos
        $vacationDays = [];
        foreach ($employee->vacationDays as $vacation) {
            $periodStart = Carbon::parse($vacation->fecha_inicio);
            $periodEnd = Carbon::parse($vacation->fecha_termino);

            // Si no intersecta con el rango, omitir
            if ($periodEnd->lt($start) || $periodStart->gt($end)) {
                continue;
            }

            $currentDate = $periodStart->copy();
            $finalDate = $periodEnd->copy();

            while ($currentDate->lte($finalDate)) {
                // Excluir domingos y festivos, y limitar al rango solicitado
                if (
                    $currentDate->gte($start) &&
                    $currentDate->lte($end) &&
                    !in_array($currentDate->toDateString(), $festivos) &&
                    $currentDate->dayOfWeek !== Carbon::SUNDAY
                ) {
                    $vacationDays[] = $currentDate->toDateString();
                }
                $currentDate->addDay();
            }
        }

        $employee->vacationDetails = array_values(array_unique($vacationDays)); // Evitar duplicados

        return $this->respond($employee);
    }

    public function getEmployeeReportPdf(Request $request)
    {
        try {
            $start = Carbon::parse($request->start);
            $end = Carbon::parse($request->end);
            $empleado_id = $request->empleado_id;

            // Validación: start no puede ser después de end
            if ($start->gt($end)) {
                return response()->json([
                    'error' => 'La fecha de inicio no puede ser posterior a la fecha de término.'
                ], 422);
            }

            // Obtener festivos como array asegurando formato DATE
            $festivos = Festivo::pluck('fecha')
                ->map(fn($date) => Carbon::parse($date)->toDateString())
                ->toArray();

            // Obtener empleado con vacaciones
            $employee = Empleado::where('id', $empleado_id)
                ->whereHas('vacationDays', function ($query) use ($start, $end) {
                    $query->where('validated', 1)
                        ->where(function ($q) use ($start, $end) {
                            $q->whereBetween('fecha_inicio', [$start, $end])
                                ->orWhereBetween('fecha_termino', [$start, $end])
                                ->orWhere(function ($q) use ($start, $end) {
                                    $q->where('fecha_inicio', '<=', $start)
                                        ->where('fecha_termino', '>=', $end);
                                });
                        });
                })
                ->with(['vacationDays' => function ($query) use ($start, $end) {
                    $query->where('validated', 1)
                        ->where(function ($q) use ($start, $end) {
                            $q->whereBetween('fecha_inicio', [$start, $end])
                                ->orWhereBetween('fecha_termino', [$start, $end])
                                ->orWhere(function ($q) use ($start, $end) {
                                    $q->where('fecha_inicio', '<=', $start)
                                        ->where('fecha_termino', '>=', $end);
                                });
                        })
                        ->select('empleado_id', 'fecha_inicio', 'fecha_termino');
                }])
                ->with('sucursal')
                ->first();

            if (!$employee) {
                return response()->json([
                    'error' => 'Empleado no encontrado o sin vacaciones registradas en este periodo.'
                ], 404);
            }

            // Generar días individuales de vacaciones
            $vacationDays = [];

            foreach ($employee->vacationDays as $vacation) {
                $periodStart = Carbon::parse($vacation->fecha_inicio);
                $periodEnd = Carbon::parse($vacation->fecha_termino);

                if ($periodEnd->lt($start) || $periodStart->gt($end)) {
                    continue;
                }

                $currentDate = $periodStart->copy();
                $finalDate = $periodEnd->copy();

                while ($currentDate->lte($finalDate)) {
                    if (
                        $currentDate->gte($start) &&
                        $currentDate->lte($end) &&
                        !in_array($currentDate->toDateString(), $festivos) &&
                        $currentDate->dayOfWeek !== Carbon::SUNDAY
                    ) {
                        $vacationDays[] = $currentDate->toDateString();
                    }
                    $currentDate->addDay();
                }
            }

            $employee->vacationDetails = array_values(array_unique($vacationDays));

            // Seguridad extra por si viene null
            if (!$employee->sucursal) {
                $employee->sucursal = (object)['nombre' => 'Sin sucursal'];
            }

            // Generar PDF
            // imagenes
            $logo1 = base64_encode(public_path('/images/logo40.png'));
            $logo2 = base64_encode(public_path('/images/logo.png'));
            $pdf = pdf::loadView('pdf.vacations.reportVacationsEmployee', [
                'empleado' => $employee,
                'start' => $start->format('d-m-Y'),
                'end' => $end->format('d-m-Y'),
                'logo1' => $logo1,
                'logo2' => $logo2
            ])->setOptions([
                'isRemoteEnabled' => true,
                'isHtml5ParserEnabled' => true
            ]);

            // Retornar PDF directo
            return response($pdf->output(), 200)
                ->header('Content-Type', 'application/pdf')
                ->header('Content-Disposition', 'inline; filename="reporte_vacaciones.pdf"');
        } catch (\Throwable $e) {
            return response()->json([
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }

    public function getEmployeeReportXls(Request $request)
    {
        $start = $request->start;
        $end = $request->end;
        $empleado_id = $request->empleado_id;

        // Validación: start no puede ser después de end
        if (Carbon::parse($start)->gt(Carbon::parse($end))) {
            return $this->respond([
                'error' => 'La fecha de inicio no puede ser posterior a la fecha de término.'
            ], 422);
        }

        // Obtener festivos como array asegurando formato DATE
        $festivos = Festivo::pluck('fecha')->map(fn($date) => Carbon::parse($date)->toDateString())->toArray();

        // Obtener el empleado
        $employee = Empleado::with([
            'vacationDays' => function ($query) use ($start, $end) {
                $query->where('validated', 1)
                    ->where(function ($q) use ($start, $end) {
                        $q->whereBetween('fecha_inicio', [$start, $end])
                            ->orWhereBetween('fecha_termino', [$start, $end])
                            ->orWhere(function ($q) use ($start, $end) {
                                $q->where('fecha_inicio', '<=', $start)
                                    ->where('fecha_termino', '>=', $end);
                            });
                    })->orderBy('created_at', 'asc');
            }
        ])->with('sucursal')->find($request->empleado_id);

        if (!$employee) {
            return $this->respond(['error' => 'Empleado no encontrado'], 404);
        }

        // Agregar vacationDetails con los días específicos
        $vacationDays = [];
        foreach ($employee->vacationDays as $vacation) {
            $periodStart = Carbon::parse($vacation->fecha_inicio);
            $periodEnd = Carbon::parse($vacation->fecha_termino);

            if ($periodEnd->lt($start) || $periodStart->gt($end)) {
                continue; // Si las vacaciones están fuera del rango, omitirlas
            }

            // Limitar los días generados al rango solicitado
            $currentDate = $periodStart->copy();
            $finalDate = $periodEnd->copy();

            while ($currentDate->lte($finalDate)) {

                if (
                    $currentDate->gte($start) &&
                    $currentDate->lte($end) &&
                    !in_array($currentDate->toDateString(), $festivos) && //  festivos
                    $currentDate->dayOfWeek !== Carbon::SUNDAY //  domingos
                ) {
                    $vacationDays[] = $currentDate->toDateString();
                }

                $currentDate->addDay();
            }
        }

        // Quitar duplicados y ordenar fechas
        $vacationDays = collect($vacationDays)
            ->unique()
            ->sort()
            ->values();

        // Armar respuesta
        $data = [
            'empleado' => [
                'id' => $employee->id,
                'nombre' => $employee->nombreCompleto,
                'sucursal' => $employee->sucursal->nombre ?? null,
                'fecha_ingreso' => $employee->fecha_de_ingreso,
            ],
            'vacaciones' => $employee->vacationDays->map(function ($vacation) {
                return [
                    'fecha_inicio' => $vacation->fecha_inicio,
                    'fecha_termino' => $vacation->fecha_termino,
                    'fecha_regreso' => $vacation->fecha_regreso,
                    'periodo' => $vacation->periodo_correspondiente,
                    'anios_cumplidos' => $vacation->anios_cumplidos,
                    'dias_periodo' => $vacation->dias_periodo,
                    'subtotal' => $vacation->subtotal_dias,
                    'disfrutados' => $vacation->dias_disfrute,
                    'pendientes' => $vacation->dias_pendientes,
                    'created_at' => $vacation->created_at,
                ];
            }),
            'dias_individuales' => $vacationDays
        ];

        return Excel::download(
            new EmployeeVacationExportXls($data),
            'reporte_vacaciones.xlsx'
        );
    }

    private function buildFlexibleReportData(Request $request)
    {
        $start = $request->filled('start') ? Carbon::parse($request->start)->startOfDay() : null;
        $end = $request->filled('end') ? Carbon::parse($request->end)->startOfDay() : null;
        $sucursal_id = $request->sucursal_id;
        $departamento_id = $request->departamento_id;
        $empleado_id = $request->empleado_id;

        if ($start && $end && $start->gt($end)) {
            return [
                'error' => 'La fecha de inicio no puede ser posterior a la fecha de término.',
                'status' => 422,
            ];
        }

        $festivos = Festivo::pluck('fecha')
            ->map(fn($date) => Carbon::parse($date)->toDateString())
            ->toArray();

        $vacationScope = function ($query) use ($start, $end) {
            $query->where('validated', 1);

            if ($start && $end) {
                $query->whereDate('fecha_inicio', '<=', $end->toDateString())
                    ->whereDate('fecha_termino', '>=', $start->toDateString());
            } elseif ($start) {
                $query->whereDate('fecha_termino', '>=', $start->toDateString());
            } elseif ($end) {
                $query->whereDate('fecha_inicio', '<=', $end->toDateString());
            }
        };

        $employees = Empleado::query()
            ->when($sucursal_id, fn($q) => $q->where('sucursal_id', $sucursal_id))
            ->when($departamento_id, fn($q) => $q->where('departamento_id', $departamento_id))
            ->when($empleado_id, fn($q) => $q->where('id', $empleado_id))
            ->whereHas('vacationDays', $vacationScope)
            ->with([
                'sucursal',
                'departamento',
                'vacationDays' => function ($query) use ($vacationScope) {
                    $vacationScope($query);
                    $query->select('empleado_id', 'fecha_inicio', 'fecha_termino')
                        ->orderBy('fecha_inicio', 'asc');
                },
            ])
            ->orderBy('apellido_paterno')
            ->orderBy('apellido_materno')
            ->orderBy('nombre')
            ->get();

        $employees = $employees->map(function ($employee) use ($start, $end, $festivos) {
            $vacationDays = [];

            foreach ($employee->vacationDays as $vacation) {
                $periodStart = Carbon::parse($vacation->fecha_inicio)->startOfDay();
                $periodEnd = Carbon::parse($vacation->fecha_termino)->startOfDay();

                if (($end && $periodStart->gt($end)) || ($start && $periodEnd->lt($start))) {
                    continue;
                }

                $currentDate = $start && $periodStart->lt($start) ? $start->copy() : $periodStart->copy();
                $finalDate = $end && $periodEnd->gt($end) ? $end->copy() : $periodEnd->copy();

                while ($currentDate->lte($finalDate)) {
                    if (
                        !in_array($currentDate->toDateString(), $festivos, true) &&
                        $currentDate->dayOfWeek !== Carbon::SUNDAY
                    ) {
                        $vacationDays[] = $currentDate->toDateString();
                    }
                    $currentDate->addDay();
                }
            }

            $uniqueDays = collect($vacationDays)->unique()->sort()->values()->all();
            $employee->vacationDetails = $uniqueDays;
            $employee->dias_tomados = count($uniqueDays);

            return $employee;
        })
            ->filter(fn($employee) => $employee->dias_tomados > 0)
            ->values();

        if ($start && $end) {
            $periodo = $start->format('d/m/Y') . ' al ' . $end->format('d/m/Y');
        } elseif ($start) {
            $periodo = 'Desde ' . $start->format('d/m/Y');
        } elseif ($end) {
            $periodo = 'Hasta ' . $end->format('d/m/Y');
        } else {
            $periodo = 'Todo el historial';
        }

        $meta = [
            'periodo' => $periodo,
            'sucursal' => $sucursal_id ? (Sucursal::find($sucursal_id)?->nombre ?? 'N/A') : 'Todas',
            'departamento' => $departamento_id ? (Departamento::find($departamento_id)?->nombre ?? 'N/A') : 'Todos',
            'empleado' => $empleado_id ? (Empleado::find($empleado_id)?->nombreCompleto ?? 'N/A') : 'Todos',
            'total_empleados' => $employees->count(),
            'total_dias' => $employees->sum('dias_tomados'),
        ];

        return [
            'employees' => $employees,
            'meta' => $meta,
        ];
    }

    public function getReportFlexible(Request $request)
    {
        $result = $this->buildFlexibleReportData($request);

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status']);
        }

        return $this->respond($result['employees']);
    }

    public function exportReportFlexibleXlsx(Request $request)
    {
        $result = $this->buildFlexibleReportData($request);

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status']);
        }

        if ($result['employees']->isEmpty()) {
            return response()->json([
                'message' => 'No hay datos para exportar con los filtros seleccionados.',
            ], 404);
        }

        $fileName = 'reporte_vacaciones_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(
            new FlexibleVacationExport($result['employees'], $result['meta']),
            $fileName
        );
    }

    public function exportReportFlexiblePdf(Request $request)
    {
        try {
            @ini_set('memory_limit', '512M');
            @set_time_limit(120);

            $result = $this->buildFlexibleReportData($request);

            if (isset($result['error'])) {
                return response()->json(['message' => $result['error']], $result['status']);
            }

            if ($result['employees']->isEmpty()) {
                return response()->json([
                    'message' => 'No hay datos para exportar con los filtros seleccionados.',
                ], 404);
            }

            $logo1 = null;
            $logo2 = null;
            if (extension_loaded('gd')) {
                $logo1Path = public_path('/images/logo40.png');
                $logo2Path = public_path('/images/logo.png');
                $logo1 = file_exists($logo1Path) ? base64_encode(file_get_contents($logo1Path)) : null;
                $logo2 = file_exists($logo2Path) ? base64_encode(file_get_contents($logo2Path)) : null;
            }

            $pdf = DomPdf::loadView('pdf.vacations.reportVacationsFlexible', [
                'employees' => $result['employees'],
                'meta' => $result['meta'],
                'logo1' => $logo1,
                'logo2' => $logo2,
                'generatedAt' => now()->format('d/m/Y H:i'),
            ])->setPaper('letter', 'landscape')->setOptions([
                'isRemoteEnabled' => false,
                'isHtml5ParserEnabled' => true,
            ]);

            return $this->respond([
                'file_name' => 'reporte_vacaciones.pdf',
                'file_base64' => base64_encode($pdf->output()),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error al generar el PDF: ' . $e->getMessage(),
            ], 500);
        }
    }
}
