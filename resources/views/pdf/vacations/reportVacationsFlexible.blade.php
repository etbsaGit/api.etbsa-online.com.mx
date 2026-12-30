<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>Reporte de Vacaciones</title>
    <style>
        body {
            font-family: 'Arial', sans-serif;
            font-size: 11px;
            color: #333;
            margin: 0;
            padding: 0;
        }

        .header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 3px solid #447c1f;
            margin-bottom: 12px;
        }

        .header-table td {
            border: none;
            padding: 4px;
            vertical-align: middle;
        }

        .title {
            text-align: center;
            font-size: 18px;
            font-weight: bold;
            color: #447c1f;
        }

        .subtitle {
            text-align: center;
            font-size: 11px;
            color: #555;
            margin-top: 3px;
        }

        .meta-box {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
            background-color: #f4f8f1;
            border: 1px solid #c5dbb6;
        }

        .meta-box td {
            border: none;
            padding: 6px 10px;
            font-size: 11px;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
        }

        .data-table th,
        .data-table td {
            border: 1px solid #447c1f;
            padding: 7px 8px;
            vertical-align: top;
        }

        .data-table th {
            background-color: #447c1f;
            color: #ffffff;
            font-weight: bold;
            text-align: left;
        }

        .data-table tbody tr:nth-child(even) {
            background-color: #f9f9f9;
        }

        .text-center {
            text-align: center;
        }

        .days-count {
            font-weight: bold;
            color: #2f5a14;
            background-color: #ebf3e6;
            font-size: 12px;
        }

        .days-list {
            font-size: 10px;
            line-height: 1.5;
            color: #2c3e50;
        }

        .footer-note {
            margin-top: 10px;
            font-size: 10px;
            color: #666;
            text-align: right;
        }
    </style>
</head>

<body>
    <table class="header-table">
        <tr>
            <td width="20%">
                @if (!empty($logo1))
                    <img src="data:image/png;base64,{{ $logo1 }}" style="width:95px; height:55px;">
                @endif
            </td>
            <td width="60%">
                <div class="title">Reporte de Vacaciones</div>
                <div class="subtitle">Generado el {{ $generatedAt }}</div>
            </td>
            <td width="20%" style="text-align: right;">
                @if (!empty($logo2))
                    <img src="data:image/png;base64,{{ $logo2 }}" style="width:110px; height:55px;">
                @endif
            </td>
        </tr>
    </table>

    <table class="meta-box">
        <tr>
            <td><strong>Periodo:</strong> {{ $meta['periodo'] }}</td>
            <td><strong>Sucursal:</strong> {{ $meta['sucursal'] }}</td>
            <td><strong>Departamento:</strong> {{ $meta['departamento'] }}</td>
        </tr>
        <tr>
            <td><strong>Empleado:</strong> {{ $meta['empleado'] }}</td>
            <td><strong>Total empleados:</strong> {{ $meta['total_empleados'] }}</td>
            <td><strong>Total días tomados:</strong> {{ $meta['total_dias'] }}</td>
        </tr>
    </table>

    <table class="data-table">
        <thead>
            <tr>
                <th width="22%">Empleado</th>
                <th width="14%">Sucursal</th>
                <th width="14%">Departamento</th>
                <th width="11%" class="text-center">Fecha ingreso</th>
                <th width="9%" class="text-center">Días</th>
                <th width="30%">Días en el periodo</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($employees as $employee)
                <tr>
                    <td><strong>{{ $employee->nombreCompleto }}</strong></td>
                    <td>{{ $employee->sucursal->nombre ?? 'Sin sucursal' }}</td>
                    <td>{{ $employee->departamento->nombre ?? 'Sin departamento' }}</td>
                    <td class="text-center">
                        {{ $employee->fecha_de_ingreso ? \Carbon\Carbon::parse($employee->fecha_de_ingreso)->format('d/m/Y') : 'N/A' }}
                    </td>
                    <td class="text-center days-count">
                        {{ $employee->dias_tomados }}
                    </td>
                    <td class="days-list">
                        {{ collect($employee->vacationDetails)->map(fn($day) => \Carbon\Carbon::parse($day)->format('d/m/Y'))->implode('  •  ') }}
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center">
                        No se encontraron registros para los filtros seleccionados.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer-note">
        * Solo se incluyen solicitudes de vacaciones autorizadas, excluyendo domingos y días festivos.
    </div>
</body>

</html>
