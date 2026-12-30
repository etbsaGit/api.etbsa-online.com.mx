<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Solicitud de Modificación — Gasolina #{{ $orden->id }}</title>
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
            background: linear-gradient(135deg, #3730a3 0%, #4f46e5 100%);
            color: #ffffff;
            padding: 24px 28px;
            text-align: left;
        }

        .header h1 {
            margin: 0 0 6px 0;
            font-size: 21px;
            font-weight: 700;
            letter-spacing: -0.3px;
        }

        .header p {
            margin: 0;
            font-size: 14px;
            color: #e0e7ff;
        }

        .badge-folio {
            display: inline-block;
            background-color: rgba(255, 255, 255, 0.2);
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: bold;
            color: #ffffff;
            margin-top: 10px;
        }

        .content {
            padding: 24px 28px;
        }

        .alert-box {
            background-color: #fffbeb;
            border: 1px solid #fde68a;
            border-left: 4px solid #d97706;
            border-radius: 6px;
            padding: 14px 18px;
            margin-bottom: 20px;
            font-size: 14px;
            line-height: 1.5;
            color: #92400e;
        }

        .section-title {
            font-size: 13px;
            font-weight: 700;
            color: #3730a3;
            border-bottom: 2px solid #e2e8f0;
            padding-bottom: 6px;
            margin-top: 22px;
            margin-bottom: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }

        .info-table td {
            padding: 7px 10px;
            font-size: 13px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: top;
        }

        .info-label {
            color: #64748b;
            font-weight: 600;
            width: 34%;
        }

        .info-value {
            color: #0f172a;
            font-weight: 500;
        }

        .changes-table {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            overflow: hidden;
            margin-bottom: 18px;
        }

        .changes-table th {
            background-color: #f8fafc;
            color: #475569;
            font-size: 12px;
            text-transform: uppercase;
            text-align: left;
            padding: 10px 12px;
            border-bottom: 1px solid #e2e8f0;
        }

        .changes-table td {
            padding: 10px 12px;
            font-size: 13px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: top;
            word-break: break-word;
        }

        .campo-badge {
            display: inline-block;
            background-color: #eef2ff;
            color: #3730a3;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 700;
        }

        .comentarios-box {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 12px 16px;
            font-size: 13px;
            color: #334155;
            margin-bottom: 18px;
        }

        .footer {
            background-color: #f8fafc;
            border-top: 1px solid #e2e8f0;
            padding: 16px 28px;
            font-size: 12px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>

<body>
    @php
        $isBidon = ($orden->tipo_destino ?? 'vehiculo') === 'bidon'
            || (empty($orden->vehicle_id) && !empty($orden->bidon_id));
        $placas = $isBidon
            ? ('Bidón: ' . ($orden->bidon?->bidon ?? 'Sin bidón'))
            : ($orden->vehicle?->placas ?? 'S/P');
        $estatusNombre = $orden->estatus?->nombre ?? 'Sin estatus';
        $nombreSolicitanteMod = $solicitante?->nombreCompleto
            ?? trim(($solicitante?->nombre ?? '') . ' ' . ($solicitante?->apellido_paterno ?? ''))
            ?: 'Usuario del sistema';
        $primerComentario = collect($modificaciones)->pluck('comentarios')->filter()->first();
    @endphp

    <div class="container">
        <div class="header">
            <h1>Solicitud de Modificación de Gasolina</h1>
            <p>Se ha registrado una solicitud de cambio que requiere autorización.</p>
            <span class="badge-folio">Folio #{{ $orden->id }} &bull; {{ $isBidon ? $placas : "Unidad {$placas}" }} &bull; {{ $estatusNombre }}</span>
        </div>

        <div class="content">
            <div class="alert-box">
                <strong>Pendiente de autorización:</strong>
                <strong>{{ $nombreSolicitanteMod }}</strong> solicitó modificar datos de la solicitud de dispersión de gasolina
                <strong>#{{ $orden->id }}</strong>. Los cambios no se aplicarán hasta ser autorizados en el sistema.
            </div>

            <div class="section-title">Datos de la Solicitud</div>
            <table class="info-table">
                <tr>
                    <td class="info-label">Folio de Solicitud</td>
                    <td class="info-value">#{{ $orden->id }}</td>
                </tr>
                <tr>
                    <td class="info-label">{{ $isBidon ? 'Bidón' : 'Unidad / Placas' }}</td>
                    <td class="info-value">
                        @if($isBidon)
                            {{ $orden->bidon?->bidon ?? 'Sin bidón' }} {{ $orden->bidon?->etiqueta ? "({$orden->bidon->etiqueta})" : '' }}
                        @else
                            {{ $placas }} {{ $orden->vehicle?->serie ? "({$orden->vehicle->serie})" : '' }}
                        @endif
                    </td>
                </tr>
                <tr>
                    <td class="info-label">Estatus Actual</td>
                    <td class="info-value">{{ $estatusNombre }}</td>
                </tr>
                <tr>
                    <td class="info-label">Solicitante de la Modificación</td>
                    <td class="info-value">{{ $nombreSolicitanteMod }}</td>
                </tr>
                <tr>
                    <td class="info-label">Litros Solicitados / Dispersados</td>
                    <td class="info-value">
                        {{ $orden->lts_solicitados ?? 0 }} L
                        @if($orden->lts_dispersados !== null)
                            / {{ $orden->lts_dispersados }} L
                        @endif
                    </td>
                </tr>
            </table>

            <div class="section-title">Cambios Solicitados</div>
            <table class="changes-table">
                <thead>
                    <tr>
                        <th style="width: 22%;">Campo</th>
                        <th style="width: 39%;">Valor Anterior</th>
                        <th style="width: 39%;">Valor Nuevo</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($modificaciones as $mod)
                        <tr>
                            <td>
                                <span class="campo-badge">
                                    {{ $mod->campo === 'recorrido_url' ? 'Ruta' : 'Usuario Final' }}
                                </span>
                            </td>
                            <td>
                                @if($mod->campo === 'recorrido_url')
                                    @if(!empty($mod->valor_antiguo))
                                        <a href="{{ $mod->valor_antiguo }}" target="_blank" style="color: #475569;">Ver ruta anterior</a>
                                    @else
                                        <span style="color: #94a3b8;">Sin ruta</span>
                                    @endif
                                @else
                                    {{ $mod->valor_antiguo_label ?? 'Sin asignar' }}
                                @endif
                            </td>
                            <td>
                                @if($mod->campo === 'recorrido_url')
                                    <a href="{{ $mod->valor_nuevo }}" target="_blank" style="color: #3730a3; font-weight: 700;">Ver ruta nueva</a>
                                @else
                                    <strong style="color: #3730a3;">{{ $mod->valor_nuevo_label ?? $mod->valor_nuevo }}</strong>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if(!empty($primerComentario))
                <div class="comentarios-box">
                    <strong>Motivo / Comentarios:</strong><br>
                    {{ $primerComentario }}
                </div>
            @endif

            <p style="font-size: 13px; color: #475569; line-height: 1.5;">
                Por favor ingresa al módulo de <strong>Dispersión de Gasolina</strong> en Corporativo ETBSA para revisar y autorizar o rechazar esta modificación.
            </p>
        </div>

        <div class="footer">
            Correo generado automáticamente por Corporativo ETBSA. Por favor no responder a este mensaje.
        </div>
    </div>
</body>

</html>
