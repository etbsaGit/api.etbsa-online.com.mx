<?php

namespace App\Mail\Vehicles;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VehicleDocumentoVigenciaMail extends Mailable
{
    use Queueable, SerializesModels;

    public const STAGE_POR_VENCER_15 = 'por_vencer_15';
    public const STAGE_RECORDATORIO_POR_VENCER = 'recordatorio_por_vencer';
    public const STAGE_VENCIDO_HOY = 'vencido_hoy';
    public const STAGE_VENCIDO_SEGUIMIENTO = 'vencido_seguimiento';

    public string $stage;
    public array $documento;
    public array $vehicle;
    public ?string $nombreResponsable;
    public int $diasRestantes;
    public string $urlVehicles;
    public string $urlMisUnidades;

    /**
     * @param string $stage Etapa de alerta (por_vencer_15, recordatorio_por_vencer, vencido_hoy, vencido_seguimiento)
     * @param array<string, mixed> $documento Datos serializados del documento vigente
     * @param array<string, mixed> $vehicle Datos serializados de la unidad
     * @param string|null $nombreResponsable Nombre del empleado responsable asignado (null si no tiene)
     * @param int $diasRestantes Días restantes (>0 por vencer, 0 vence hoy, <0 vencido)
     */
    public function __construct(
        string $stage,
        array $documento,
        array $vehicle,
        ?string $nombreResponsable,
        int $diasRestantes,
        ?string $urlVehicles = null,
        ?string $urlMisUnidades = null
    ) {
        $this->stage = $stage;
        $this->documento = $documento;
        $this->vehicle = $vehicle;
        $this->nombreResponsable = $nombreResponsable;
        $this->diasRestantes = $diasRestantes;
        $this->urlVehicles = $urlVehicles ?: 'https://corporativo.etbsa-online.com.mx/#/vehicles';
        $this->urlMisUnidades = $urlMisUnidades ?: 'https://corporativo.etbsa-online.com.mx/#/mis-unidades';
    }

    /**
     * Metadatos legibles según tipo_documento ('seguro', 'tarjeta_circulacion', 'verificacion').
     *
     * @return array{titulo: string, subtitulo: string, label_folio: string, label_detalle: string, label_emision: string, label_vencimiento: string}
     */
    public static function categoriaMeta(string $tipoDocumento): array
    {
        return match ($tipoDocumento) {
            'seguro' => [
                'titulo' => 'Seguro Vehicular',
                'subtitulo' => 'Póliza de seguro y cobertura',
                'label_folio' => 'No. de Póliza',
                'label_detalle' => 'Aseguradora / Cobertura',
                'label_emision' => 'Inicio de vigencia',
                'label_vencimiento' => 'Fin de vigencia (Vencimiento)',
            ],
            'tarjeta_circulacion' => [
                'titulo' => 'Tarjeta de Circulación',
                'subtitulo' => 'Permiso estatal de circulación',
                'label_folio' => 'Folio de Tarjeta',
                'label_detalle' => 'Entidad / Estado',
                'label_emision' => 'Fecha de expedición',
                'label_vencimiento' => 'Fecha de vencimiento',
            ],
            'verificacion' => [
                'titulo' => 'Verificación Vehicular',
                'subtitulo' => 'Control periódico de emisiones',
                'label_folio' => 'Folio / Certificado',
                'label_detalle' => 'Periodo / Holograma',
                'label_emision' => 'Fecha de verificación',
                'label_vencimiento' => 'Próxima verificación (Límite)',
            ],
            default => [
                'titulo' => ucfirst(str_replace('_', ' ', $tipoDocumento)),
                'subtitulo' => 'Documento del expediente vehicular',
                'label_folio' => 'Folio / Referencia',
                'label_detalle' => 'Detalle',
                'label_emision' => 'Fecha de emisión',
                'label_vencimiento' => 'Fecha de vencimiento',
            ],
        };
    }

    public function envelope(): Envelope
    {
        $meta = self::categoriaMeta((string) ($this->documento['tipo_documento'] ?? ''));
        $tituloDoc = $meta['titulo'];
        $placas = $this->vehicle['placas'] ?? 'S/P';
        $diasAbs = abs($this->diasRestantes);

        $subject = match ($this->stage) {
            self::STAGE_POR_VENCER_15 => "[Corporativo ETBSA] Próximo a vencer en {$this->diasRestantes} días: {$tituloDoc} - Unidad {$placas}",
            self::STAGE_RECORDATORIO_POR_VENCER => "⚠️ [Recordatorio] {$tituloDoc} vence en {$this->diasRestantes} " . ($this->diasRestantes === 1 ? 'día' : 'días') . " - Unidad {$placas} | Corporativo ETBSA",
            self::STAGE_VENCIDO_HOY => "🚨 [Vence Hoy] {$tituloDoc} vence el día de hoy - Unidad {$placas} | Corporativo ETBSA",
            default => "🚨 [Documento Vencido] {$tituloDoc} venció hace {$diasAbs} " . ($diasAbs === 1 ? 'día' : 'días') . " - Unidad {$placas} | Corporativo ETBSA",
        };

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        $meta = self::categoriaMeta((string) ($this->documento['tipo_documento'] ?? ''));

        return new Content(
            view: 'emails.Vehicles.documento_vigencia',
            with: [
                'stage' => $this->stage,
                'meta' => $meta,
                'documento' => $this->documento,
                'vehicle' => $this->vehicle,
                'nombreResponsable' => $this->nombreResponsable,
                'diasRestantes' => $this->diasRestantes,
                'diasVencido' => abs($this->diasRestantes),
                'urlVehicles' => $this->urlVehicles,
                'urlMisUnidades' => $this->urlMisUnidades,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
