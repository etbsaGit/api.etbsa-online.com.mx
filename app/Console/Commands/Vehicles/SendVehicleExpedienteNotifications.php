<?php

namespace App\Console\Commands\Vehicles;

use App\Mail\Vehicles\VehicleDocumentoVigenciaMail;
use App\Models\Empleado;
use App\Models\VehiclesDocumentos;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendVehicleExpedienteNotifications extends Command
{
    protected $signature = 'vehicles:send-expediente-notifications
                            {--date= : Fecha a evaluar en formato YYYY-MM-DD (por defecto hoy en America/Mexico_City)}
                            {--documento= : Filtrar únicamente un ID específico de vehicles_documentos}
                            {--vehicle= : Filtrar únicamente un ID específico de unidad (vehicles.id)}
                            {--stage= : Forzar etapa para pruebas: por_vencer_15, recordatorio_por_vencer, vencido_hoy o vencido_seguimiento}
                            {--to= : Redirigir envío de prueba únicamente a este correo (sin CC real)}
                            {--dry-run : Simula la ejecución mostrando alertas y destinatarios sin enviar correos}
                            {--force : Envía aunque ya exista registro de envío hoy para ese documento}';

    protected $description = 'Envía alertas por correo al empleado responsable y al coordinador de compras sobre documentos del expediente vehicular próximos a vencer (15 días antes y cada 3er día) y vencidos (día de vencimiento y un día sí / un día no).';

    public function handle(): int
    {
        $timezone = 'America/Mexico_City';
        $dateOption = $this->option('date');
        $docFilterId = $this->option('documento') ? (int) $this->option('documento') : null;
        $vehicleFilterId = $this->option('vehicle') ? (int) $this->option('vehicle') : null;
        $forcedStage = $this->option('stage') ? strtolower(trim((string) $this->option('stage'))) : null;
        $overrideTo = $this->option('to') ? trim((string) $this->option('to')) : null;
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

        $validStages = [
            VehicleDocumentoVigenciaMail::STAGE_POR_VENCER_15,
            VehicleDocumentoVigenciaMail::STAGE_RECORDATORIO_POR_VENCER,
            VehicleDocumentoVigenciaMail::STAGE_VENCIDO_HOY,
            VehicleDocumentoVigenciaMail::STAGE_VENCIDO_SEGUIMIENTO,
        ];

        if ($forcedStage !== null && !in_array($forcedStage, $validStages, true)) {
            $this->error("Opción --stage inválida: '{$forcedStage}'. Valores válidos: " . implode(', ', $validStages));
            return self::FAILURE;
        }

        if ($overrideTo !== null && !filter_var($overrideTo, FILTER_VALIDATE_EMAIL)) {
            $this->error("El correo indicado en --to='{$overrideTo}' no es válido.");
            return self::FAILURE;
        }

        $this->info('====================================================================');
        $this->info('Notificaciones de Expediente de Papeleo y Vigencias Vehiculares');
        $this->info("Fecha evaluada : {$targetDate->toDateString()}");
        if ($docFilterId) {
            $this->info("Filtro doc ID  : #{$docFilterId}");
        }
        if ($vehicleFilterId) {
            $this->info("Filtro unidad  : #{$vehicleFilterId}");
        }
        if ($forcedStage) {
            $this->info("Etapa forzada  : {$forcedStage}");
        }
        if ($overrideTo) {
            $this->warn("Redirección To : {$overrideTo} (modo prueba)");
        }
        if ($dryRun) {
            $this->warn('MODO SIMULACIÓN (DRY-RUN) - No se enviarán correos reales');
        }
        $this->info('====================================================================');

        // Obtener correo activo de Coordinación de Compras
        $coordCompras = Empleado::whereHas('puesto', function ($q) {
            $q->whereRaw('LOWER(nombre) = ?', ['coordinador de compras']);
        })->whereHas('estatus', function ($q) {
            $q->whereRaw('LOWER(nombre) = ?', ['activo']);
        })->with('user:id,name,email')->first();

        $correoCoord = trim((string) ($coordCompras?->correo_institucional ?: ($coordCompras?->user?->email ?? '')));
        if (!filter_var($correoCoord, FILTER_VALIDATE_EMAIL)) {
            $correoCoord = null;
        }

        // Consultar documentos vigentes con fecha de vencimiento de vehículos activos
        $docsQuery = VehiclesDocumentos::where('es_vigente', true)
            ->whereNotNull('fecha_vencimiento')
            ->whereHas('vehicle', fn ($q) => $q->where('activo', 1))
            ->with([
                'vehicle' => function ($q) {
                    $q->with([
                        'marca:id,nombre',
                        'modelo:id,nombre',
                        'tipo:id,nombre',
                        'sucursal:id,nombre',
                        'departamento:id,nombre',
                        'estatus:id,nombre',
                        'responsable' => function ($qr) {
                            $qr->with([
                                'user:id,name,email',
                                'estatus:id,nombre',
                            ]);
                        },
                    ]);
                },
            ])
            ->orderBy('fecha_vencimiento', 'asc')
            ->orderBy('id', 'asc');

        if ($docFilterId) {
            $docsQuery->where('id', $docFilterId);
        }

        if ($vehicleFilterId) {
            $docsQuery->where('vehicle_id', $vehicleFilterId);
        }

        $documentos = $docsQuery->get();

        if ($documentos->isEmpty()) {
            $this->info('No se encontraron documentos vigentes con fecha de vencimiento para evaluar.');
            return self::SUCCESS;
        }

        $evaluados = 0;
        $enviados = 0;
        $noCorrespondeHoy = 0;
        $omitidosDuplicado = 0;
        $sinCorreo = 0;
        $errores = 0;

        foreach ($documentos as $doc) {
            $evaluados++;
            $doc->setAppends([]);

            $vehicle = $doc->vehicle;
            if (!$vehicle) {
                continue;
            }

            try {
                $venceDate = Carbon::parse($doc->fecha_vencimiento, $timezone)->startOfDay();
            } catch (\Throwable $e) {
                continue;
            }

            $diasRestantes = (int) $targetDate->diffInDays($venceDate, false);
            $stage = $forcedStage ?: $this->resolveNotificationStage($diasRestantes);

            if ($stage === null) {
                $noCorrespondeHoy++;
                continue;
            }

            // Datos del responsable asignado a la unidad
            $responsable = $vehicle->responsable;
            $nombreResponsable = null;
            $correoResponsable = null;

            if ($responsable) {
                $estatusResp = mb_strtolower(trim((string) ($responsable->estatus?->nombre ?? '')));
                if ($estatusResp === 'activo') {
                    $responsable->setAppends(['nombreCompleto', 'apellidoCompleto']);
                    $nombreResponsable = preg_replace('/\s+/', ' ', trim((string) $responsable->nombreCompleto))
                        ?: ($responsable->user?->name ?: null);

                    $candidateEmail = trim((string) ($responsable->correo_institucional ?: ($responsable->user?->email ?? '')));
                    if (filter_var($candidateEmail, FILTER_VALIDATE_EMAIL)) {
                        $correoResponsable = $candidateEmail;
                    }
                }
            }

            // Construir destinatarios (Para + CC sin duplicados)
            if ($overrideTo !== null) {
                $primaryTo = $overrideTo;
                $ccList = [];
            } else {
                $recipients = collect([$correoResponsable, $correoCoord])
                    ->filter(fn ($e) => !empty($e))
                    ->unique(fn ($e) => strtolower($e))
                    ->values();

                if ($recipients->isEmpty()) {
                    $sinCorreo++;
                    $this->warn("  [SIN CORREO] Doc #{$doc->id} ({$doc->tipo_documento}) - Unidad " . ($vehicle->placas ?: 'S/P'));
                    continue;
                }

                $primaryTo = $recipients->first();
                $ccList = $recipients->slice(1)->values()->all();
            }

            $dedupKey = "vehicles_doc_vigencia_mail:{$targetDate->toDateString()}:doc_{$doc->id}:{$stage}";
            if (!$dryRun && !$force && $overrideTo === null && Cache::has($dedupKey)) {
                $omitidosDuplicado++;
                $this->comment("  [OMITIDO] Ya enviado hoy Doc #{$doc->id} ({$stage}) - Unidad " . ($vehicle->placas ?: 'S/P'));
                continue;
            }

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

            $documentoPayload = [
                'id' => (int) $doc->id,
                'tipo_documento' => (string) $doc->tipo_documento,
                'folio_o_poliza' => trim((string) ($doc->folio_o_poliza ?? '')),
                'detalle_extra' => trim((string) ($doc->detalle_extra ?? '')),
                'fecha_emision' => $doc->fecha_emision,
                'fecha_emision_fmt' => $this->formatDateDisplay($doc->fecha_emision),
                'fecha_vencimiento' => $doc->fecha_vencimiento,
                'fecha_vencimiento_fmt' => $this->formatDateDisplay($doc->fecha_vencimiento),
                'observaciones' => trim((string) ($doc->observaciones ?? '')),
            ];

            $meta = VehicleDocumentoVigenciaMail::categoriaMeta($documentoPayload['tipo_documento']);
            $destSummary = $primaryTo . (!empty($ccList) ? ' (CC: ' . implode(', ', $ccList) . ')' : '');

            if ($dryRun) {
                $enviados++;
                $this->line(
                    "  [SIMULADO] [{$stage} | días={$diasRestantes}] {$vehiclePayload['placas']} - {$meta['titulo']} (vence {$documentoPayload['fecha_vencimiento_fmt']}) -> {$destSummary}"
                );
                continue;
            }

            try {
                $mail = Mail::to($primaryTo);
                if (!empty($ccList)) {
                    $mail->cc($ccList);
                }

                $mail->send(new VehicleDocumentoVigenciaMail(
                    stage: $stage,
                    documento: $documentoPayload,
                    vehicle: $vehiclePayload,
                    nombreResponsable: $nombreResponsable,
                    diasRestantes: $diasRestantes,
                ));

                if ($overrideTo === null) {
                    $ttlEndOfDay = Carbon::now($timezone)->endOfDay()->addHour();
                    Cache::put($dedupKey, true, $ttlEndOfDay);
                }

                $enviados++;
                $this->info(
                    "  [ENVIADO] [{$stage} | días={$diasRestantes}] {$vehiclePayload['placas']} - {$meta['titulo']} -> {$destSummary}"
                );
            } catch (\Throwable $e) {
                $errores++;
                $this->error(
                    "  [ERROR] Falló envío Doc #{$doc->id} ({$vehiclePayload['placas']} - {$meta['titulo']}): " . $e->getMessage()
                );
                Log::error(
                    "vehicles:send-expediente-notifications - Error enviando Doc #{$doc->id} ({$stage}) a {$destSummary}: " . $e->getMessage()
                );
            }
        }

        $this->newLine();
        $accionLabel = $dryRun ? 'simulados' : 'enviados';
        $this->info(
            "Resumen: {$evaluados} vigentes evaluados | {$enviados} correos {$accionLabel} | {$noCorrespondeHoy} sin alerta hoy | {$sinCorreo} sin correo válido | {$omitidosDuplicado} omitidos por duplicidad | {$errores} con error."
        );

        return $errores > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Determina si hoy corresponde enviar correo según los días restantes para el vencimiento:
     * - 15 días antes: aviso preventivo inicial
     * - Entre 14 y 1 días antes: cada 3er día a partir del día -15 (faltando 12, 9, 6 y 3 días)
     * - Día 0: correo de documento vencido el día que vence
     * - Después del vencimiento (< 0): un día sí y un día no (hace 2, 4, 6, 8... días)
     */
    private function resolveNotificationStage(int $diasRestantes): ?string
    {
        if ($diasRestantes === 15) {
            return VehicleDocumentoVigenciaMail::STAGE_POR_VENCER_15;
        }

        if ($diasRestantes > 0 && $diasRestantes < 15 && ((15 - $diasRestantes) % 3 === 0)) {
            return VehicleDocumentoVigenciaMail::STAGE_RECORDATORIO_POR_VENCER;
        }

        if ($diasRestantes === 0) {
            return VehicleDocumentoVigenciaMail::STAGE_VENCIDO_HOY;
        }

        if ($diasRestantes < 0 && (abs($diasRestantes) % 2 === 0)) {
            return VehicleDocumentoVigenciaMail::STAGE_VENCIDO_SEGUIMIENTO;
        }

        return null;
    }

    private function formatDateDisplay(?string $dateStr): string
    {
        if (empty($dateStr)) {
            return '-';
        }

        try {
            return Carbon::parse($dateStr)->format('d/m/Y');
        } catch (\Throwable $e) {
            return (string) $dateStr;
        }
    }
}
