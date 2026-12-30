<?php

namespace App\Jobs;

use App\Http\Controllers\Api\OCGasolinaVehicleController;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendGasolinaNotificationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60, 180];

    public int $timeout = 60;

    /**
     * @param string $event 'solicitud' | 'autorizacion' | 'dispersada' | 'modificacion'
     * @param int|array<int, int> $dispersionIds
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $event,
        public int|array $dispersionIds,
        public array $context = []
    ) {}

    public function handle(): void
    {
        /** @var OCGasolinaVehicleController $controller */
        $controller = app(OCGasolinaVehicleController::class);
        $ids = is_array($this->dispersionIds) ? $this->dispersionIds : [$this->dispersionIds];
        $createdByUserId = isset($this->context['created_by_user_id'])
            ? (int) $this->context['created_by_user_id']
            : null;

        foreach ($ids as $dispersionId) {
            $dispersionId = (int) $dispersionId;
            if ($dispersionId <= 0) {
                continue;
            }

            try {
                match ($this->event) {
                    'solicitud' => $this->handleSolicitud($controller, $dispersionId, $createdByUserId),
                    'autorizacion' => $this->handleAutorizacion(
                        $controller,
                        $dispersionId,
                        (bool) ($this->context['autorizado'] ?? true),
                        (bool) ($this->context['notify_cc'] ?? false),
                        $createdByUserId
                    ),
                    'dispersada' => $this->handleDispersada($controller, $dispersionId, $createdByUserId),
                    'modificacion' => $this->handleModificacion(
                        $controller,
                        $dispersionId,
                        (string) ($this->context['grupo_uuid'] ?? ''),
                        $createdByUserId
                    ),
                    default => Log::warning("SendGasolinaNotificationsJob: evento desconocido '{$this->event}' para #{$dispersionId}"),
                };
            } catch (\Throwable $e) {
                Log::error("Error en SendGasolinaNotificationsJob ({$this->event}) para solicitud #{$dispersionId}: " . $e->getMessage());
                throw $e;
            }
        }
    }

    private function handleSolicitud(OCGasolinaVehicleController $controller, int $dispersionId, ?int $createdByUserId): void
    {
        $controller->mailSolicitudGasolina($dispersionId);
        $controller->mailNotificadosGasolina($dispersionId);
        $controller->sendPushNotificacionSolicitud($dispersionId);
        $controller->sendPushNotificacionNotificados($dispersionId, $createdByUserId);
    }

    private function handleAutorizacion(
        OCGasolinaVehicleController $controller,
        int $dispersionId,
        bool $autorizado,
        bool $notifyCc,
        ?int $createdByUserId
    ): void {
        $controller->mailDispersionAutorizacion($dispersionId, $autorizado);
        $controller->sendPushNotificacionAutorizacion($dispersionId, $createdByUserId);
        if ($autorizado && $notifyCc) {
            $controller->sendPushNotificacionToCC($dispersionId, $createdByUserId);
        }
    }

    private function handleDispersada(
        OCGasolinaVehicleController $controller,
        int $dispersionId,
        ?int $createdByUserId
    ): void {
        $controller->mailGasolinaDispersada($dispersionId);
        $controller->sendPushNotificacionDispersada($dispersionId, $createdByUserId);
    }

    private function handleModificacion(
        OCGasolinaVehicleController $controller,
        int $dispersionId,
        string $grupoUuid,
        ?int $createdByUserId
    ): void {
        if ($grupoUuid === '') {
            return;
        }
        $controller->mailModificacionGasolina($dispersionId, $grupoUuid);
        $controller->sendPushNotificacionModificacion($dispersionId, $grupoUuid, $createdByUserId);
    }
}
