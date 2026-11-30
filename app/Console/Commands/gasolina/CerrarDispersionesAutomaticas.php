<?php

namespace App\Console\Commands\Gasolina;

use App\Models\Estatus;
use App\Models\User;
use App\Models\VehiclesDispersionGasolina;
use App\Models\VehiclesGasolinaBitacora;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CerrarDispersionesAutomaticas extends Command
{
    protected $signature = 'gasolina:cerrar-dispersiones-automaticas';

    protected $description = 'Marca como Dispersada con 0 Lts solicitados y 0 Lts dispersados las solicitudes automáticas que no fueron atendidas en la semana.';

    public function handle(): int
    {
        $estatusDispersada = Estatus::where('nombre', 'Dispersada')
            ->where('tipo_estatus', 'servicio-unidad')
            ->first();

        if (!$estatusDispersada) {
            $this->error('No se encontró el estatus "Dispersada" para servicio-unidad.');
            Log::error('gasolina:cerrar-dispersiones-automaticas - Estatus "Dispersada" no encontrado.');
            return self::FAILURE;
        }

        $estatusCerradosIds = Estatus::where('tipo_estatus', 'servicio-unidad')
            ->whereIn('nombre', ['Dispersada', 'No Autorizado'])
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->all();

        $bitacoraUserId = User::whereHas('empleado', function ($q) {
            $q->whereHas('puesto', fn($p) => $p->where('nombre', 'Coordinador de compras'))
                ->whereHas('estatus', fn($e) => $e->where('nombre', 'Activo'));
        })->value('id') ?? User::value('id');

        if (!$bitacoraUserId) {
            $this->error('No se encontró un usuario válido para registrar la bitácora.');
            return self::FAILURE;
        }

        $pendientesAutomaticas = VehiclesDispersionGasolina::where('is_automatica', true)
            ->whereNotIn('estatus_id', $estatusCerradosIds)
            ->get();

        if ($pendientesAutomaticas->isEmpty()) {
            $this->info('No hay solicitudes de dispersión automáticas pendientes por cerrar.');
            return self::SUCCESS;
        }

        $cerradas = 0;

        foreach ($pendientesAutomaticas as $dispersion) {
            DB::transaction(function () use ($dispersion, $estatusDispersada, $bitacoraUserId) {
                $ltsAnteriores = (int) ($dispersion->lts_solicitados ?? 0);

                $dispersion->update([
                    'estatus_id' => $estatusDispersada->id,
                    'lts_solicitados' => 0,
                    'lts_dispersados' => 0,
                ]);

                VehiclesGasolinaBitacora::create([
                    'dispersion_id' => $dispersion->id,
                    'estatus_id' => $estatusDispersada->id,
                    'user_id' => $bitacoraUserId,
                    'comentarios' => "Solicitud automática marcada como dispersada en 0 Lts por cierre semanal sin atención (Lts originales: {$ltsAnteriores} L)",
                ]);
            });

            $cerradas++;
        }

        $this->info("Cierre semanal de dispersiones automáticas completado. Solicitudes cerradas en 0 Lts: {$cerradas}.");

        return self::SUCCESS;
    }
}
