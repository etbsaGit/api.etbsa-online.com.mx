<?php

namespace App\Mail\Vehicles;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VehicleChecklistTrimestralMail extends Mailable
{
    use Queueable, SerializesModels;

    public const TIPO_INICIO_TRIMESTRE = 'inicio_trimestre';
    public const TIPO_RECORDATORIO = 'recordatorio';

    public string $tipo;
    public string $nombreEmpleado;
    public array $vehicles;
    public int $trimestre;
    public int $anio;
    public string $urlPortal;

    /**
     * @param string $tipo 'inicio_trimestre' | 'recordatorio'
     * @param string $nombreEmpleado Nombre completo del usuario/responsable
     * @param array<int, array<string, mixed>> $vehicles Lista de unidades asignadas/pendientes
     * @param int $trimestre Trimestre (1..4)
     * @param int $anio Año de la revisión
     * @param string|null $urlPortal Enlace directo al módulo
     */
    public function __construct(
        string $tipo,
        string $nombreEmpleado,
        array $vehicles,
        int $trimestre,
        int $anio,
        ?string $urlPortal = null
    ) {
        $this->tipo = $tipo;
        $this->nombreEmpleado = $nombreEmpleado;
        $this->vehicles = array_values($vehicles);
        $this->trimestre = $trimestre;
        $this->anio = $anio;
        $this->urlPortal = $urlPortal ?: 'https://corporativo.etbsa-online.com.mx/#/revision-flotillas';
    }

    public static function quarterOrdinal(int $quarter): string
    {
        return match ($quarter) {
            1 => '1er',
            2 => '2do',
            3 => '3er',
            4 => '4to',
            default => "{$quarter}to",
        };
    }

    public static function quarterMonthsRange(int $quarter): string
    {
        return match ($quarter) {
            1 => 'Enero – Marzo',
            2 => 'Abril – Junio',
            3 => 'Julio – Septiembre',
            4 => 'Octubre – Diciembre',
            default => '',
        };
    }

    public function envelope(): Envelope
    {
        $count = count($this->vehicles);
        $plural = $count > 1;
        $ordinal = self::quarterOrdinal($this->trimestre);
        $firstPlacas = $this->vehicles[0]['placas'] ?? 'S/P';

        if ($this->tipo === self::TIPO_INICIO_TRIMESTRE) {
            $subject = $plural
                ? "[Corporativo ETBSA] Inicio de {$ordinal} Trimestre {$this->anio}: Realiza el Checklist de tus {$count} unidades asignadas"
                : "[Corporativo ETBSA] Inicio de {$ordinal} Trimestre {$this->anio}: Realiza el Checklist de tu unidad asignada ({$firstPlacas})";
        } else {
            $subject = $plural
                ? "⚠️ [Recordatorio] Tienes {$count} unidades pendientes de Checklist Trimestral (T{$this->trimestre} - {$this->anio}) | Corporativo ETBSA"
                : "⚠️ [Recordatorio] Tu unidad {$firstPlacas} sigue pendiente de Checklist Trimestral (T{$this->trimestre} - {$this->anio}) | Corporativo ETBSA";
        }

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        $count = count($this->vehicles);
        $plural = $count > 1;
        $isQuarter = $this->tipo === self::TIPO_INICIO_TRIMESTRE;

        return new Content(
            view: 'emails.Vehicles.checklist_trimestral',
            with: [
                'tipo' => $this->tipo,
                'isQuarter' => $isQuarter,
                'nombreEmpleado' => $this->nombreEmpleado,
                'vehicles' => $this->vehicles,
                'count' => $count,
                'plural' => $plural,
                'trimestre' => $this->trimestre,
                'anio' => $this->anio,
                'ordinalTrimestre' => self::quarterOrdinal($this->trimestre),
                'rangoMeses' => self::quarterMonthsRange($this->trimestre),
                'urlPortal' => $this->urlPortal,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
