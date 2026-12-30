<?php

namespace App\Exports;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class GasolinaDispersionExport
{
    protected $dispersiones;
    protected string $periodoLabel;

    public function __construct($dispersiones, string $periodoLabel = 'General')
    {
        $this->dispersiones = $dispersiones;
        $this->periodoLabel = $periodoLabel;
    }

    public function generateRawXlsx(): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('Corporativo ETBSA')
            ->setTitle('Reporte de Dispersiones y Rutas de Gasolina')
            ->setSubject('Dispersiones y Rutas de Gasolina');

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Dispersiones de Gasolina');
        $sheet->setShowGridLines(true);

        // Encabezado del Reporte
        $sheet->mergeCells('A1:H1');
        $sheet->setCellValue('A1', 'REPORTE DE DISPERSIONES DE GASOLINA Y RUTAS');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        $sheet->mergeCells('A2:H2');
        $sheet->setCellValue('A2', 'Periodo: ' . $this->periodoLabel . '   |   Generado: ' . Carbon::now('America/Mexico_City')->format('d/m/Y h:i A'));
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '334155']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(20);

        // Cabeceras de Columnas
        $headers = [
            'A4' => 'Folio',
            'B4' => 'Tipo',
            'C4' => 'Fecha de Solicitud',
            'D4' => 'Unidad',
            'E4' => 'Usuario que Solicitó',
            'F4' => 'Litros Dispersados',
            'G4' => 'Estatus de la Solicitud',
            'H4' => 'Link de la Ruta (Google Maps)',
        ];

        foreach ($headers as $cell => $label) {
            $sheet->setCellValue($cell, $label);
        }

        $sheet->getStyle('A4:H4')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0284C7']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(22);

        $rowIdx = 5;
        $totalLtsDispersados = 0;

        foreach ($this->dispersiones as $item) {
            $folio = '#' . $item->id;

            $fechaSolicitud = $item->created_at
                ? Carbon::parse($item->created_at)->format('d/m/Y h:i A')
                : '-';

            if ($item->tipo_destino === 'bidon') {
                $bidonPartes = array_filter([
                    'BIDÓN:',
                    $item->bidon?->bidon ?? 'Sin bidón',
                    $item->bidon?->etiqueta ? "({$item->bidon->etiqueta})" : '',
                    $item->bidon?->edenred_id ? "- Edenred: {$item->bidon->edenred_id}" : '',
                ]);
                $unidadLabel = implode(' ', $bidonPartes);
            } else {
                $placas = $item->vehicle?->placas ?? 'S/P';
                $nombreUnidad = $item->vehicle?->nombre_unidad ?? '';
                $serie = $item->vehicle?->serie ?? '';
                $unidadPartes = array_filter([
                    $placas,
                    $nombreUnidad && $nombreUnidad !== 'Unidad' ? "({$nombreUnidad})" : '',
                    $serie ? "- {$serie}" : '',
                ]);
                $unidadLabel = implode(' ', $unidadPartes);
            }

            $solicitante = $item->solicitante?->nombreCompleto
                ?? ($item->solicitante ? trim($item->solicitante->nombre . ' ' . $item->solicitante->apellido_paterno . ' ' . $item->solicitante->apellido_materno) : null)
                ?? $item->registrador?->empleado?->nombreCompleto
                ?? $item->registrador?->name
                ?? 'No especificado';

            $ltsDispersados = $item->lts_dispersados !== null
                ? (int) $item->lts_dispersados
                : 0;
            $totalLtsDispersados += $ltsDispersados;

            $estatusNombre = $item->estatus?->nombre ?? 'Sin estatus';
            $rutaUrl = !empty($item->recorrido_url) ? trim($item->recorrido_url) : 'Sin ruta adjunta';
            $tipoSolicitud = $item->is_automatica ? 'Automática' : 'Manual';

            $sheet->setCellValue("A{$rowIdx}", $folio);
            $sheet->setCellValue("B{$rowIdx}", $tipoSolicitud);
            $sheet->setCellValue("C{$rowIdx}", $fechaSolicitud);
            $sheet->setCellValue("D{$rowIdx}", $unidadLabel);
            $sheet->setCellValue("E{$rowIdx}", $solicitante);
            $sheet->setCellValue("F{$rowIdx}", $item->lts_dispersados !== null ? $ltsDispersados : 'Pendiente');
            $sheet->setCellValue("G{$rowIdx}", $estatusNombre);
            $sheet->setCellValue("H{$rowIdx}", $rutaUrl);

            if (!empty($item->recorrido_url) && (str_starts_with($rutaUrl, 'http://') || str_starts_with($rutaUrl, 'https://'))) {
                $sheet->getCell("H{$rowIdx}")->getHyperlink()->setUrl($rutaUrl);
                $sheet->getStyle("H{$rowIdx}")->applyFromArray([
                    'font' => ['color' => ['rgb' => '0284C7'], 'underline' => true],
                ]);
            }

            // Zebra striping
            if ($rowIdx % 2 === 0) {
                $sheet->getStyle("A{$rowIdx}:H{$rowIdx}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('F8FAFC');
            }

            $rowIdx++;
        }

        $lastDataRow = max(5, $rowIdx - 1);

        if ($rowIdx > 5) {
            $sheet->getStyle("A5:H{$lastDataRow}")->applyFromArray([
                'borders' => [
                    'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                ],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle("A5:C{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F5:G{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            // Fila de Totales
            $sheet->setCellValue("E{$rowIdx}", 'TOTAL LITROS DISPERSADOS:');
            $sheet->setCellValue("F{$rowIdx}", $totalLtsDispersados);
            $sheet->getStyle("A{$rowIdx}:H{$rowIdx}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '0F172A']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                'borders' => [
                    'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '94A3B8']],
                    'bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '94A3B8']],
                ],
            ]);
            $sheet->getStyle("E{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("F{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet->mergeCells('A5:H5');
            $sheet->setCellValue('A5', 'No se encontraron dispersiones registradas en el periodo seleccionado.');
            $sheet->getStyle('A5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Auto-ajustar ancho de columnas
        foreach (range('A', 'H') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $sheet->setAutoFilter("A4:H{$lastDataRow}");

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');
        return ob_get_clean();
    }
}
