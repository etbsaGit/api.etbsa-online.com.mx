<?php

namespace App\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class FlexibleVacationExport implements FromArray, WithHeadings, WithColumnWidths, WithTitle, WithEvents
{
    protected $employees;
    protected $meta;

    public function __construct($employees, array $meta = [])
    {
        $this->employees = $employees;
        $this->meta = $meta;
    }

    public function title(): string
    {
        return 'Reporte de Vacaciones';
    }

    public function columnWidths(): array
    {
        return [
            'A' => 36,
            'B' => 22,
            'C' => 24,
            'D' => 18,
            'E' => 16,
            'F' => 52,
        ];
    }

    public function array(): array
    {
        $rows = [];

        foreach ($this->employees as $employee) {
            $diasFormatted = collect($employee->vacationDetails ?? [])
                ->map(fn($d) => Carbon::parse($d)->format('d/m/Y'))
                ->implode('  •  ');

            $rows[] = [
                $employee->nombreCompleto ?? trim(($employee->nombre ?? '') . ' ' . ($employee->apellido_paterno ?? '') . ' ' . ($employee->apellido_materno ?? '')),
                $employee->sucursal->nombre ?? 'Sin sucursal',
                $employee->departamento->nombre ?? 'Sin departamento',
                $employee->fecha_de_ingreso ? Carbon::parse($employee->fecha_de_ingreso)->format('d/m/Y') : 'N/A',
                (int) ($employee->dias_tomados ?? count($employee->vacationDetails ?? [])),
                $diasFormatted,
            ];
        }

        return $rows;
    }

    public function headings(): array
    {
        return [
            'Empleado',
            'Sucursal',
            'Departamento',
            'Fecha de ingreso',
            'Días tomados',
            'Días en el periodo',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $totalEmpleados = (int) ($this->meta['total_empleados'] ?? count($this->employees));
                $totalDias = (int) ($this->meta['total_dias'] ?? 0);
                $promedio = $totalEmpleados > 0 ? number_format($totalDias / $totalEmpleados, 1) : '0.0';

                // Insertar 5 filas superiores para encabezado corporativo y resumen
                $sheet->insertNewRowBefore(1, 5);

                // Fila 1: Banner principal
                $sheet->setCellValue('A1', 'REPORTE DE VACACIONES');
                $sheet->mergeCells('A1:F1');
                $sheet->getRowDimension(1)->setRowHeight(32);
                $sheet->getStyle('A1:F1')->applyFromArray([
                    'font' => [
                        'name' => 'Calibri',
                        'bold' => true,
                        'size' => 15,
                        'color' => ['argb' => 'FFFFFFFF'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FF447C1F'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);

                // Fila 2: Subtítulo con fecha de generación
                $sheet->setCellValue('A2', 'Generado el ' . now()->format('d/m/Y H:i') . '   |   Solo solicitudes autorizadas (excluye domingos y festivos)');
                $sheet->mergeCells('A2:F2');
                $sheet->getRowDimension(2)->setRowHeight(20);
                $sheet->getStyle('A2:F2')->applyFromArray([
                    'font' => [
                        'name' => 'Calibri',
                        'italic' => true,
                        'size' => 9.5,
                        'color' => ['argb' => 'FF2F5A14'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FFEBF3E6'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);

                // Fila 3: Filtros aplicados
                $sheet->setCellValue('A3', 'Periodo: ' . ($this->meta['periodo'] ?? 'Todo el historial'));
                $sheet->mergeCells('A3:B3');
                $sheet->setCellValue('C3', 'Sucursal: ' . ($this->meta['sucursal'] ?? 'Todas'));
                $sheet->setCellValue('D3', 'Depto: ' . ($this->meta['departamento'] ?? 'Todos'));
                $sheet->mergeCells('D3:E3');
                $sheet->setCellValue('F3', 'Empleado: ' . ($this->meta['empleado'] ?? 'Todos'));
                $sheet->getRowDimension(3)->setRowHeight(22);
                $sheet->getStyle('A3:F3')->applyFromArray([
                    'font' => [
                        'name' => 'Calibri',
                        'bold' => true,
                        'size' => 10,
                        'color' => ['argb' => 'FF333333'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FFF7FAF5'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical' => Alignment::VERTICAL_CENTER,
                        'indent' => 1,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['argb' => 'FFC5DBB6'],
                        ],
                    ],
                ]);

                // Fila 4: Resumen de totales
                $sheet->setCellValue('A4', "Total de empleados: {$totalEmpleados}");
                $sheet->mergeCells('A4:B4');
                $sheet->setCellValue('C4', "Total de días tomados: {$totalDias}");
                $sheet->mergeCells('C4:D4');
                $sheet->setCellValue('E4', "Promedio: {$promedio} días / empleado");
                $sheet->mergeCells('E4:F4');
                $sheet->getRowDimension(4)->setRowHeight(22);
                $sheet->getStyle('A4:F4')->applyFromArray([
                    'font' => [
                        'name' => 'Calibri',
                        'bold' => true,
                        'size' => 10,
                        'color' => ['argb' => 'FF2F5A14'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FFE8F1E2'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['argb' => 'FFC5DBB6'],
                        ],
                    ],
                ]);

                // Fila 5: Separador
                $sheet->getRowDimension(5)->setRowHeight(10);

                // Fila 6: Encabezados de tabla
                $sheet->getRowDimension(6)->setRowHeight(26);
                $sheet->getStyle('A6:F6')->applyFromArray([
                    'font' => [
                        'name' => 'Calibri',
                        'bold' => true,
                        'size' => 11,
                        'color' => ['argb' => 'FFFFFFFF'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FF447C1F'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['argb' => 'FF366418'],
                        ],
                    ],
                ]);

                $lastDataRow = $sheet->getHighestRow();

                if ($lastDataRow >= 7) {
                    // Estilo general de filas de datos
                    $sheet->getStyle("A7:F{$lastDataRow}")->applyFromArray([
                        'font' => [
                            'name' => 'Calibri',
                            'size' => 10.5,
                            'color' => ['argb' => 'FF222222'],
                        ],
                        'alignment' => [
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['argb' => 'FFD9E2D5'],
                            ],
                        ],
                    ]);

                    // Zebra striping + altura cómoda
                    for ($row = 7; $row <= $lastDataRow; $row++) {
                        $sheet->getRowDimension($row)->setRowHeight(24);
                        if ($row % 2 === 0) {
                            $sheet->getStyle("A{$row}:D{$row}")->getFill()
                                ->setFillType(Fill::FILL_SOLID)
                                ->getStartColor()->setARGB('FFF9FBF8');
                            $sheet->getStyle("F{$row}")->getFill()
                                ->setFillType(Fill::FILL_SOLID)
                                ->getStartColor()->setARGB('FFF9FBF8');
                        }
                    }

                    // Alineaciones específicas por columna
                    $sheet->getStyle("A7:A{$lastDataRow}")->getFont()->setBold(true);
                    $sheet->getStyle("D7:D{$lastDataRow}")
                        ->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    // Columna E (Días tomados) destacada
                    $sheet->getStyle("E7:E{$lastDataRow}")->applyFromArray([
                        'font' => [
                            'bold' => true,
                            'size' => 11,
                            'color' => ['argb' => 'FF2F5A14'],
                        ],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['argb' => 'FFEBF3E6'],
                        ],
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                    ]);
                    $sheet->getStyle("E7:E{$lastDataRow}")
                        ->getNumberFormat()
                        ->setFormatCode('#,##0');

                    // Columna F (Detalle de días) con ajuste de texto
                    $sheet->getStyle("F7:F{$lastDataRow}")
                        ->getAlignment()
                        ->setWrapText(true);

                    // Fila de totales al final
                    $totalRow = $lastDataRow + 1;
                    $sheet->setCellValue("A{$totalRow}", 'TOTAL GENERAL');
                    $sheet->mergeCells("A{$totalRow}:C{$totalRow}");
                    $sheet->setCellValue("D{$totalRow}", "{$totalEmpleados} empleados");
                    $sheet->setCellValue("E{$totalRow}", "=SUM(E7:E{$lastDataRow})");
                    $sheet->setCellValue("F{$totalRow}", '');
                    $sheet->getRowDimension($totalRow)->setRowHeight(26);
                    $sheet->getStyle("A{$totalRow}:F{$totalRow}")->applyFromArray([
                        'font' => [
                            'name' => 'Calibri',
                            'bold' => true,
                            'size' => 11,
                            'color' => ['argb' => 'FF2F5A14'],
                        ],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['argb' => 'FFDCECD1'],
                        ],
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                        'borders' => [
                            'top' => [
                                'borderStyle' => Border::BORDER_MEDIUM,
                                'color' => ['argb' => 'FF447C1F'],
                            ],
                            'bottom' => [
                                'borderStyle' => Border::BORDER_MEDIUM,
                                'color' => ['argb' => 'FF447C1F'],
                            ],
                            'left' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['argb' => 'FFC5DBB6'],
                            ],
                            'right' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['argb' => 'FFC5DBB6'],
                            ],
                        ],
                    ]);
                    $sheet->getStyle("A{$totalRow}")
                        ->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("E{$totalRow}")
                        ->getNumberFormat()
                        ->setFormatCode('#,##0');

                    // Filtro automático en encabezados
                    $sheet->setAutoFilter("A6:F{$lastDataRow}");
                }

                // Fijar encabezados al desplazarse
                $sheet->freezePane('A7');

                // Configuración de impresión: horizontal ajustado a 1 página de ancho
                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
                $sheet->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.35)->setRight(0.35);
            },
        ];
    }
}
