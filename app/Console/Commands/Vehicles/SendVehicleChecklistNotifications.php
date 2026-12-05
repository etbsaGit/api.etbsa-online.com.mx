<?php

namespace App\Console\Commands\Vehicles;

use App\Mail\Vehicles\VehicleChecklistTrimestralMail;
use App\Models\Empleado;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendVehicleChecklistNotifications extends Command
{
    protected $signature = 'vehicles:send-checklist-notifications
                            {--type=auto : Tipo de envío: auto, inicio_trimestre o recordatorio}
                            {--date= : Fecha a evaluar en formato YYYY-MM-DD (por defecto hoy en America/Mexico_City)}
                            {--empleado= : ID de empleado específico a evaluar (útil para pruebas)}
                            {--dry-run : Simula la ejecución mostrando destinatarios sin enviar correos}
                            {--force : Envía aunque ya exista registro de envío hoy para el destinatario}';

    protected $description = 'Envía correos a usuarios/responsables de vehículos al iniciar trimestre y recordatorios cada 3er día sobre unidades sin checklist en el trimestre actual.';

    public function handle(): int
    {
        $timezone = 'America/Mexico_City';
        $dateOption = $this->option('date');
        $typeOption = strtolower(trim((string) ($this->option('type') ?: 'auto')));
        $empleadoFilterId = $this->option('empleado') ? (int) $this->option('empleado') : null;
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        try {
            $targetDate = $dateOption
                ? Carbon::parse($dateOption, $timezone)->startOfDay()
                : Carbon::now($timezone)->startOfDay();
        } catch (\Throwable $e) {
            $this->error("Fecha inválida en --date={$dateOption}: " . $e->getMessage());
            return self::FAILURE;
        }

        $currentQuarter = (int) $targetDate->quarter;
        $currentYear = (int) $targetDate->year;
        $quarterStart = $targetDate->copy()->startOfQuarter()->startOfDay();
        $daysSinceQuarterStart = (int) $quarterStart->diffInDays($targetDate);

        if ($typeOption === 'auto') {
            if ($daysSinceQuarterStart === 0) {
                $resolvedType = VehicleChecklistTrimestralMail::TIPO_INICIO_TRIMESTRE;
            } elseif ($daysSinceQuarterStart > 0 && ($daysSinceQuarterStart % 3 === 0)) {
                $resolvedType = VehicleChecklistTrimestralMail::TIPO_RECORDATORIO;
            } else {
                $this->info(
                    "Fecha {$targetDate->toDateString()} (día +{$daysSinceQuarterStart} del T{$currentQuarter}-{$currentYear}): hoy no corresponde envío automático."
                );
                return self::SUCCESS;
            }
        } elseif (in_array($typeOption, [
            VehicleChecklistTrimestralMail::TIPO_INICIO_TRIMESTRE,
            VehicleChecklistTrimestralMail::TIPO_RECORDATORIO,
        ], true)) {
            $resolvedType = $typeOption;
        } else {
            $this->error("Opción --type inválida: '{$typeOption}'. Usa auto, inicio_trimestre o recordatorio.");
            return self::FAILURE;
        }

        $this->info('==============================================================');
        $this->info('Notificaciones de Checklist Trimestral de Flotillas');
        $this->info("Fecha evaluada : {$targetDate->toDateString()} (T{$currentQuarter} - {$currentYear}, día +{$daysSinceQuarterStart})");
        $this->info("Tipo de envío  : {$resolvedType}");
        if ($empleadoFilterId) {
            $this->info("Filtro empleado: #{$empleadoFilterId}");
        }
        if ($dryRun) {
            $this->warn('MODO SIMULACIÓN (DRY-RUN) - No se enviarán correos reales');
        }
        $this->info('==============================================================');

        // Consultar vehículos activos; si es recordatorio, filtrar solo los que NO tienen checklist en el trimestre actual
        $vehiclesQuery = Vehicle::where('activo', 1)
            ->with([
                'marca:id,nombre',
                'modelo:id,nombre',
                'tipo:id,nombre',
                'sucursal:id,nombre',
                'departamento:id,nombre',
                'estatus:id,nombre',
                'empleados' => function ($q) {
                    $q->with([
                        'user:id,name,email',
                        'estatus:id,nombre',
                    ]);
                },
            ])
            ->orderBy('placas', 'asc');

        if ($resolvedType === VehicleChecklistTrimestralMail::TIPO_RECORDATORIO) {
            $vehiclesQuery->whereDoesntHave('checklist', function ($q) use ($currentQuarter, $currentYear) {
                $q->where('trimestre_revision', $currentQuarter)
                    ->whereYear('fecha_revision', $currentYear);
            });
        }

        $vehicles = $vehiclesQuery->get();

        if ($vehicles->isEmpty()) {
            $this->info('No se encontraron unidades activas que requieran notificación para este criterio.');
            return self::SUCCESS;
        }

        $vehicleIds = $vehicles->pluck('id')->map(fn($id) => (int) $id)->all();

        // Respaldo adicional por empleados que tengan asignado empleados.vehicle_id directamente
        $directResponsablesByVehicle = Empleado::whereIn('vehicle_id', $vehicleIds)
            ->with([
                'user:id,name,email',
                'estatus:id,nombre',
            ])
            ->get()
            ->groupBy('vehicle_id');

        $recipientsMap = [];

        foreach ($vehicles as $vehicle) {
            $nombreUnidad = trim((string) $vehicle->nombre_unidad);
            if (!empty($vehicle->anio) && !str_contains($nombreUnidad, (string) $vehicle->anio)) {
                $nombreUnidad = trim($nombreUnidad . ' ' . $vehicle->anio);
            }

            $vehiclePayload = [
                'id' => (int) $vehicle->id,
                'placas' => trim((string) ($vehicle->placas ?: 'S/P')),
                'unidad' => $nombreUnidad ?: 'Unidad',
                'serie' => trim((string) ($vehicle->serie ?: 'N/A')),
                'sucursal' => trim((string) ($vehicle->sucursal?->nombre ?? '')),
                'departamento' => trim((string) ($vehicle->departamento?->nombre ?? '')),
            ];

            $assignedEmployees = $vehicle->empleados
                ->concat($directResponsablesByVehicle->get($vehicle->id, collect()))
                ->unique('id');

            foreach ($assignedEmployees as $emp) {
                if (!$emp) {
                    continue;
                }

                if ($empleadoFilterId && (int) $emp->id !== $empleadoFilterId) {
                    continue;
                }

                $estatusNombre = mb_strtolower(trim((string) ($emp->estatus?->nombre ?? '')));
                if ($estatusNombre !== 'activo') {
                    continue;
                }

                $emp->setAppends(['nombreCompleto', 'apellidoCompleto']);
                $empId = (int) $emp->id;

                if (!isset($recipientsMap[$empId])) {
                    $fullName = preg_replace('/\s+/', ' ', trim((string) $emp->nombreCompleto)) ?: ($emp->user?->name ?: 'Colaborador');
                    $email = trim((string) ($emp->correo_institucional ?: ($emp->user?->email ?? '')));

                    $recipientsMap[$empId] = [
                        'empleado_id' => $empId,
                        'nombre' => $fullName,
                        'email' => $email,
                        'vehicles' => [],
                    ];
                }

                $recipientsMap[$empId]['vehicles'][$vehiclePayload['id']] = $vehiclePayload;
            }
        }

        if (empty($recipientsMap)) {
            $this->info('No hay usuarios/responsables activos con unidades aplicables para notificar.');
            return self::SUCCESS;
        }

        $enviados = 0;
        $omitidosDuplicado = 0;
        $sinCorreo = 0;
        $errores = 0;

        foreach ($recipientsMap as $empId => $recipient) {
            $email = $recipient['email'];
            $nombre = $recipient['nombre'];
            $empVehicles = array_values($recipient['vehicles']);
            $placasResumen = implode(', ', array_map(fn($v) => $v['placas'], $empVehicles));

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $sinCorreo++;
                $this->warn("  [SIN CORREO] Empleado #{$empId} ({$nombre}) - Unidades: {$placasResumen}");
                continue;
            }

            $dedupKey = "vehicles_checklist_mail:{$resolvedType}:{$targetDate->toDateString()}:emp_{$empId}";
            if (!$dryRun && !$force && Cache::has($dedupKey)) {
                $omitidosDuplicado++;
                $this->comment("  [OMITIDO] Ya enviado hoy a {$nombre} <{$email}>");
                continue;
            }

            if ($dryRun) {
                $enviados++;
                $this->line("  [SIMULADO] Para: {$nombre} <{$email}> | Unidades (" . count($empVehicles) . "): {$placasResumen}");
                continue;
            }

            try {
                Mail::to($email)->send(new VehicleChecklistTrimestralMail(
                    tipo: $resolvedType,
                    nombreEmpleado: $nombre,
                    vehicles: $empVehicles,
                    trimestre: $currentQuarter,
                    anio: $currentYear,
                ));

                $ttlEndOfDay = Carbon::now($timezone)->endOfDay()->addHour();
                Cache::put($dedupKey, true, $ttlEndOfDay);

                $enviados++;
                $this->info("  [ENVIADO] {$nombre} <{$email}> | Unidades (" . count($empVehicles) . "): {$placasResumen}");
            } catch (\Throwable $e) {
                $errores++;
                $this->error("  [ERROR] Falló envío a {$nombre} <{$email}>: " . $e->getMessage());
                Log::error("vehicles:send-checklist-notifications - Error enviando correo ({$resolvedType}) a Empleado #{$empId} <{$email}>: " . $e->getMessage());
            }
        }

        $this->newLine();
        $accionLabel = $dryRun ? 'simulados' : 'enviados';
        $this->info(
            "Resumen: {$enviados} correos {$accionLabel}, {$sinCorreo} sin correo válido, {$omitidosDuplicado} omitidos por duplicidad, {$errores} con error."
        );

        return $errores > 0 ? self::FAILURE : self::SUCCESS;
    }
}
