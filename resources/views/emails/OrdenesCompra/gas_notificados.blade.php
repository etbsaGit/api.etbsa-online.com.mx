<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notificación de Solicitud de Dispersión de Gasolina #{{ $orden->id }}</title>
    <style>
        body {
            font-family: 'Segoe UI', Arial, Helvetica, sans-serif;
            background-color: #f1f5f9;
            color: #334155;
            margin: 0;
            padding: 20px 0;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }

        .container {
            max-width: 720px;
            margin: 0 auto;
            background-color: #ffffff;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            border: 1px solid #e2e8f0;
        }

        .header {
            background: linear-gradient(135deg, #1e3a8a 0%, #0284c7 100%);
            color: #ffffff;
            padding: 24px 28px;
            text-align: left;
        }

        .header h1 {
            margin: 0 0 6px 0;
            font-size: 22px;
            font-weight: 700;
            letter-spacing: -0.5px;
        }

        .header p {
            margin: 0;
            font-size: 14px;
            color: #bae6fd;
        }

        .badge-folio {
            display: inline-block;
            background-color: rgba(255, 255, 255, 0.2);
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: bold;
            color: #ffffff;
            margin-top: 8px;
        }

        .content {
            padding: 24px 28px;
        }

        .intro {
            font-size: 15px;
            line-height: 1.6;
            color: #334155;
            margin-bottom: 20px;
        }

        .cargo-highlight-box {
            background-color: #eff6ff;
            border: 1px solid #bfdbfe;
            border-left: 4px solid #1d4ed8;
            border-radius: 6px;
            padding: 14px 18px;
            margin-bottom: 18px;
            font-size: 15px;
            line-height: 1.5;
            color: #1e3a8a;
        }

        .fuel-summary-box {
            background-color: #fff7ed;
            border: 1px solid #fed7aa;
            border-left: 4px solid #ea580c;
            border-radius: 6px;
            padding: 14px 18px;
            margin-bottom: 22px;
        }

        .fuel-summary-box table {
            width: 100%;
            border-collapse: collapse;
        }

        .fuel-summary-label {
            font-size: 11px;
            text-transform: uppercase;
            color: #9a3412;
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        .fuel-summary-value {
            font-size: 20px;
            font-weight: 800;
            color: #c2410c;
        }

        .section-title {
            font-size: 14px;
            font-weight: 700;
            color: #1e3a8a;
            border-bottom: 2px solid #e2e8f0;
            padding-bottom: 6px;
            margin-top: 24px;
            margin-bottom: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .grid-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 10px;
            margin: 0 -10px 10px -10px;
        }

        .info-card {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 10px 14px;
            vertical-align: top;
        }

        .info-label {
            font-size: 11px;
            text-transform: uppercase;
            color: #64748b;
            font-weight: 600;
            margin-bottom: 3px;
        }

        .info-value {
            font-size: 14px;
            font-weight: 600;
            color: #0f172a;
        }

        .badge-placa {
            display: inline-block;
            background-color: #0284c7;
            color: #ffffff;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 0.5px;
        }

        .footer {
            background-color: #f8fafc;
            border-top: 1px solid #e2e8f0;
            padding: 18px 28px;
            text-align: center;
            font-size: 12px;
            color: #94a3b8;
        }
    </style>
</head>

<body>
    @php
        $nombreUsuario = $orden->solicitante?->nombreCompleto
            ?? ($orden->solicitante ? trim($orden->solicitante->nombre . ' ' . $orden->solicitante->apellido_paterno . ' ' . $orden->solicitante->apellido_materno) : null)
            ?? $orden->registrador?->empleado?->nombreCompleto
            ?? $orden->registrador?->name
            ?? 'Un usuario';

        $cargosResumen = ($orden->cargos && $orden->cargos->count() > 0)
            ? $orden->cargos->map(function ($c) {
                $pct = rtrim(rtrim(number_format((float) $c->porcentaje, 2, '.', ''), '0'), '.');
                $sucNombre = $c->sucursalCargo?->nombre ?? 'N/A';
                $depNombre = $c->deptoCargo?->nombre;
                return ($depNombre ? "{$sucNombre} / {$depNombre}" : $sucNombre) . " ({$pct}%)";
            })->implode(', ')
            : 'No especificado';
        $isBidon = ($orden->tipo_destino ?? 'vehiculo') === 'bidon'
            || (empty($orden->vehicle_id) && !empty($orden->bidon_id));
        $kmEvento = $isBidon ? null : ($orden->km_evento ?? $orden->vehicle?->km);
        $ltsSolicitados = $orden->lts_solicitados ?? 0;
        $tipoCombustible = $orden->tipoCombustible?->nombre ?? 'No especificado';
    @endphp

    <div class="container">
        <!-- Encabezado -->
        <div class="header">
            <h1>Aviso de Solicitud de Dispersión de Gasolina</h1>
            <p>Has sido incluido como empleado notificado en esta solicitud de combustible.</p>
            <div>
                <span class="badge-folio">
                    Solicitud #{{ $orden->id }} &bull; Gasolina
                </span>
            </div>
        </div>

        <div class="content">
            <div class="cargo-highlight-box">
                <strong>{{ $nombreUsuario }}</strong> ha creado una solicitud de dispersión de gasolina con cargo a:
                <strong>{{ $cargosResumen }}</strong>.
            </div>

            <p class="intro">
                A continuación se presenta la información detallada de la solicitud registrada:
            </p>

            <!-- Resumen de Combustible -->
            <div class="fuel-summary-box">
                <table cellpadding="0" cellspacing="0">
                    <tr>
                        <td width="50%">
                            <div class="fuel-summary-label">Litros Solicitados</div>
                            <div class="fuel-summary-value">{{ number_format($ltsSolicitados) }} Lts</div>
                        </td>
                        @if($isBidon)
                            <td width="50%">
                                <div class="fuel-summary-label">Tipo de Combustible</div>
                                <div class="fuel-summary-value" style="color: #ea580c;">
                                    {{ $tipoCombustible }}
                                </div>
                            </td>
                        @else
                            <td width="50%">
                                <div class="fuel-summary-label">Kilometraje Reportado</div>
                                <div class="fuel-summary-value" style="color: #ea580c;">
                                    {{ $kmEvento ? number_format($kmEvento) . ' km' : 'N/A' }}
                                </div>
                            </td>
                        @endif
                    </tr>
                </table>
            </div>

            @if($isBidon)
                <!-- Datos del Bidón -->
                <div class="section-title">Datos del Bidón</div>
                <table class="grid-table">
                    <tr>
                        <td class="info-card" width="34%">
                            <div class="info-label">Bidón</div>
                            <div class="info-value">
                                <span class="badge-placa" style="background-color: #d97706;">{{ $orden->bidon?->bidon ?? 'Sin bidón' }}</span>
                            </div>
                        </td>
                        <td class="info-card" width="33%">
                            <div class="info-label">Etiqueta</div>
                            <div class="info-value">{{ $orden->bidon?->etiqueta ?? 'N/A' }}</div>
                        </td>
                        <td class="info-card" width="33%">
                            <div class="info-label">ID Edenred</div>
                            <div class="info-value" style="font-family: monospace;">{{ $orden->bidon?->edenred_id ?? 'N/A' }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td class="info-card">
                            <div class="info-label">Sucursal</div>
                            <div class="info-value">{{ $orden->bidon?->sucursal?->nombre ?? 'N/A' }}</div>
                        </td>
                        <td class="info-card">
                            <div class="info-label">Departamento</div>
                            <div class="info-value">{{ $orden->bidon?->departamento?->nombre ?? 'N/A' }}</div>
                        </td>
                        <td class="info-card">
                            <div class="info-label">Responsable</div>
                            <div class="info-value">{{ $orden->bidon?->responsable?->nombreCompleto ?? 'Sin asignar' }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td class="info-card">
                            <div class="info-label">OT</div>
                            <div class="info-value">{{ $orden->ot ?: 'N/A' }}</div>
                        </td>
                        <td class="info-card">
                            <div class="info-label">N° Económico</div>
                            <div class="info-value">{{ $orden->n_eco ?: 'N/A' }}</div>
                        </td>
                        <td class="info-card">
                            <div class="info-label">Tipo de Combustible</div>
                            <div class="info-value">{{ $tipoCombustible }}</div>
                        </td>
                    </tr>
                </table>
            @else
                <!-- Datos de la Unidad / Vehículo -->
                <div class="section-title">Datos de la Unidad</div>
                <table class="grid-table">
                    <tr>
                        <td class="info-card" width="25%">
                            <div class="info-label">Placas</div>
                            <div class="info-value">
                                <span class="badge-placa">{{ $orden->vehicle?->placas ?? 'S/P' }}</span>
                            </div>
                        </td>
                        <td class="info-card" width="25%">
                            <div class="info-label">Kilometraje</div>
                            <div class="info-value" style="color: #ea580c; font-weight: 700;">
                                {{ $kmEvento ? number_format($kmEvento) . ' km' : 'N/A' }}
                            </div>
                        </td>
                        <td class="info-card" width="25%">
                            <div class="info-label">Sucursal Unidad</div>
                            <div class="info-value">{{ $orden->vehicle?->sucursal?->nombre ?? 'N/A' }}</div>
                        </td>
                        <td class="info-card" width="25%">
                            <div class="info-label">Línea</div>
                            <div class="info-value">{{ $orden->vehicle?->linea?->nombre ?? 'N/A' }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td class="info-card">
                            <div class="info-label">Serie (VIN)</div>
                            <div class="info-value" style="font-family: monospace;">{{ $orden->vehicle?->serie ?? 'N/A' }}</div>
                        </td>
                        <td class="info-card">
                            <div class="info-label">Departamento Unidad</div>
                            <div class="info-value">{{ $orden->vehicle?->departamento?->nombre ?? 'N/A' }}</div>
                        </td>
                        <td class="info-card" colspan="2">
                            <div class="info-label">Unidad (Marca / Modelo / Tipo / Versión)</div>
                            <div class="info-value">{{ $orden->vehicle?->nombre_unidad ?? 'No definido' }}</div>
                        </td>
                    </tr>
                </table>
            @endif

            <!-- Datos del Solicitante y Cargo -->
            <div class="section-title">Información de Solicitud y Cargo</div>
            <table class="grid-table">
                <tr>
                    <td class="info-card" width="50%">
                        <div class="info-label">Empleado Solicitante</div>
                        <div class="info-value">{{ $nombreUsuario }}</div>
                    </td>
                    <td class="info-card" width="50%">
                        <div class="info-label">Fecha de Registro</div>
                        <div class="info-value">
                            {{ $orden->created_at ? \Carbon\Carbon::parse($orden->created_at)->format('d/m/Y h:i A') : 'N/A' }}
                        </div>
                    </td>
                </tr>
                <tr>
                    <td class="info-card" {{ $isBidon ? 'colspan=2' : 'width=50%' }}>
                        <div class="info-label">Fecha Requerida de Dispersión</div>
                        <div class="info-value" style="color: #0284c7; font-weight: 700;">
                            {{ $orden->fecha_requerida ? \Carbon\Carbon::parse($orden->fecha_requerida)->format('d/m/Y') : 'No especificada' }}
                        </div>
                    </td>
                    @if(!$isBidon)
                        <td class="info-card" width="50%">
                            <div class="info-label">Recorrido (Google Maps)</div>
                            <div class="info-value">
                                @if($orden->recorrido_url)
                                    <a href="{{ $orden->recorrido_url }}" target="_blank" style="color: #0284c7; text-decoration: underline; font-weight: 700;">
                                        Ver recorrido en Google Maps
                                    </a>
                                @else
                                    No especificado
                                @endif
                            </div>
                        </td>
                    @endif
                </tr>
                <tr>
                    <td class="info-card" colspan="2">
                        <div class="info-label">Distribución de Cargos (Sucursal / Departamento)</div>
                        <div class="info-value">
                            @if($orden->cargos && $orden->cargos->count() > 0)
                                @foreach($orden->cargos as $cargo)
                                    <div>
                                        {{ $cargo->sucursalCargo?->nombre ?? 'N/A' }}@if($cargo->deptoCargo) / {{ $cargo->deptoCargo->nombre }}@endif
                                        <strong>({{ rtrim(rtrim(number_format((float) $cargo->porcentaje, 2, '.', ''), '0'), '.') }}%)</strong>
                                    </div>
                                @endforeach
                            @else
                                No especificado
                            @endif
                        </div>
                    </td>
                </tr>
                <tr>
                    <td class="info-card" colspan="2">
                        <div class="info-label">Notas / Observaciones</div>
                        <div class="info-value">{{ $orden->notas ?: 'Sin observaciones adicionales' }}</div>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Pie de página -->
        <div class="footer">
            Este correo es una notificación automática generada por el sistema Corporativo ETBSA.<br>
            Por favor, no responda directamente a esta dirección de correo electrónico.
        </div>
    </div>
</body>

</html>
