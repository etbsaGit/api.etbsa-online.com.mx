<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('tracking:send-tracking-reminders')
            ->days([
                Schedule::MONDAY,
                Schedule::TUESDAY,
                Schedule::WEDNESDAY,
                Schedule::THURSDAY,
                Schedule::FRIDAY,
                Schedule::SATURDAY,
            ])
            ->at('09:05');

        // Registra los dias a cuenta de vacaciones a quien cumple aniversario laboral (Pasada principal)
        $schedule->command('vacations:apply-dias-cuenta')
            ->dailyAt('00:00')
            ->timezone('America/Mexico_City')
            ->withoutOverlapping(60)
            ->onOneServer();

        // Pasada de respaldo (auto-recuperación si el servidor se interrumpió o estuvo apagado a las 00:00)
        $schedule->command('vacations:apply-dias-cuenta')
            ->dailyAt('07:00')
            ->timezone('America/Mexico_City')
            ->withoutOverlapping(60)
            ->onOneServer();
        // Pasada de respaldo (auto-recuperación si el servidor se interrumpió o estuvo apagado a las 07:00)
        $schedule->command('vacations:apply-dias-cuenta')
            ->dailyAt('10:00')
            ->timezone('America/Mexico_City')
            ->withoutOverlapping(60)
            ->onOneServer();

        // Genera solicitudes de dispersión de gasolina automáticas ya autorizadas cada lunes a las 8:00 AM
        // $schedule->command('gasolina:generar-dispersiones-automaticas')
        //     ->mondays()
        //     ->at('08:00')
        //     ->timezone('America/Mexico_City')
        //     ->withoutOverlapping(60)
        //     ->onOneServer();

        // Cierra cada domingo por la noche las solicitudes automáticas que no se atendieron en la semana (Dispersada en 0 Lts)
        // $schedule->command('gasolina:cerrar-dispersiones-automaticas')
        //     ->sundays()
        //     ->at('23:00')
        //     ->timezone('America/Mexico_City')
        //     ->withoutOverlapping(60)
        //     ->onOneServer();

        // Notificaciones por correo de Revisión Trimestral de Flotillas (día 1 de cada trimestre y recordatorio cada 3er día a las 9:00 AM)
        // $schedule->command('vehicles:send-checklist-notifications')
        //     ->dailyAt('09:00')
        //     ->timezone('America/Mexico_City')
        //     ->withoutOverlapping(60)
        //     ->onOneServer();

        // Notificaciones por correo de Expediente de Papeleo y Vigencias Vehiculares (15 días antes, cada 3er día previo, día de vencimiento y un día sí / un día no tras vencer)
        // $schedule->command('vehicles:send-expediente-notifications')
        //     ->dailyAt('09:00')
        //     ->timezone('America/Mexico_City')
        //     ->withoutOverlapping(60)
        //     ->onOneServer();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
