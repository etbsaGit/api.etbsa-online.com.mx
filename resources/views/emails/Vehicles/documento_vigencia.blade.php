<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $meta['titulo'] }} - Unidad {{ $vehicle['placas'] ?? 'S/P' }}</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #e9eceb;
            color: #1f2937;
            margin: 0;
            padding: 24px 12px;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }

        .email-container {
            max-width: 620px;
            margin: 0 auto;
            background-color: #ffffff;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.08);
            border: 1px solid #d1d5db;
        }

        .grid-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px;
            margin: 0 -8px;
        }

        .grid-cell {
            width: 50%;
            background-color: #f8faf9;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            padding: 10px 12px;
            vertical-align: top;
        }

        @media only screen and (max-width: 520px) {
            .grid-cell {
                display: block !important;
                width: 100% !important;
                box-sizing: border-box !important;
                margin-bottom: 8px !important;
            }
        }
    </style>
</head>

<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #e9eceb; color: #1f2937; margin: 0; padding: 24px 12px;">
    @php
        $isExpiredStage = in_array($stage, ['vencido_hoy', 'vencido_seguimiento'], true);
        $isReminderPre = $stage === 'recordatorio_por_vencer';

        // Paleta visual según etapa
        if ($stage === 'por_vencer_15') {
            $accentStrip = '#d97706';
            $headerBg = '#5b6d66';
            $badgeBgHeader = '#d97706';
            $badgeLabel = "AVISO PREVENTIVO · VENCE EN {$diasRestantes} DÍAS";
            $headerTitle = "{$meta['titulo']} Próximo a Vencer";
            $headerSubtitle = "Expediente de Papeleo y Vigencias · Unidad " . ($vehicle['placas'] ?: 'S/P');

            $calloutBg = '#fffbeb';
            $calloutBorder = '#d97706';
            $calloutBoxBorder = '#fde68a';
            $calloutTitleColor = '#92400e';
            $calloutTextColor = '#78350f';
            $calloutTitle = "⏳ Atención Preventiva: Vencimiento en {$diasRestantes} días";
            $calloutBody = "El documento vigente de <strong>{$meta['titulo']}</strong> de la unidad <strong>" . e($vehicle['placas'] ?: 'S/P') . "</strong> está próximo a vencer el día <strong>" . e($documento['fecha_vencimiento_fmt'] ?? '-') . "</strong>. Te solicitamos gestionar su renovación y actualizar el expediente oportunamente.";

            $statusPillBg = '#fef3c7';
            $statusPillColor = '#92400e';
            $statusPillBorder = '#fcd34d';
            $statusPillText = "Por vencer ({$diasRestantes} días)";
            $ctaBg = '#5b6d66';
            $ctaLabel = 'Revisar Expediente de la Unidad';
            $cadenceNote = 'Este es el aviso preventivo de 15 días previos al vencimiento. Si el documento no es actualizado en el sistema, se enviará un recordatorio cada 3er día hasta su atención.';
        } elseif ($isReminderPre) {
            $diasWord = $diasRestantes === 1 ? 'día' : 'días';
            $accentStrip = '#ea580c';
            $headerBg = '#5b6d66';
            $badgeBgHeader = '#ea580c';
            $badgeLabel = "RECORDATORIO CADA 3 DÍAS · FALTAN " . strtoupper("{$diasRestantes} {$diasWord}");
            $headerTitle = "Recordatorio: {$meta['titulo']} Próximo a Vencer";
            $headerSubtitle = "Aún no se registra actualización en el expediente · Unidad " . ($vehicle['placas'] ?: 'S/P');

            $calloutBg = '#fff7ed';
            $calloutBorder = '#ea580c';
            $calloutBoxBorder = '#fed7aa';
            $calloutTitleColor = '#9a3412';
            $calloutTextColor = '#7c2d12';
            $calloutTitle = "⚠️ Recordatorio de Vigencia: Faltan {$diasRestantes} {$diasWord}";
            $calloutBody = "A la fecha aún no se ha actualizado en el portal el documento de <strong>{$meta['titulo']}</strong> de la unidad <strong>" . e($vehicle['placas'] ?: 'S/P') . "</strong>, cuya vigencia concluye el <strong>" . e($documento['fecha_vencimiento_fmt'] ?? '-') . "</strong>.";

            $statusPillBg = '#ffedd5';
            $statusPillColor = '#9a3412';
            $statusPillBorder = '#fdba74';
            $statusPillText = "Vence en {$diasRestantes} {$diasWord}";
            $ctaBg = '#ea580c';
            $ctaLabel = 'Actualizar Documento en el Portal';
            $cadenceNote = 'Este recordatorio se envía cada 3er día mientras el documento continúe próximo a vencer sin renovarse en el expediente.';
        } elseif ($stage === 'vencido_hoy') {
            $accentStrip = '#7f1d1d';
            $headerBg = '#b91c1c';
            $badgeBgHeader = 'rgba(0, 0, 0, 0.28)';
            $badgeLabel = 'ATENCIÓN INMEDIATA · VENCE EL DÍA DE HOY';
            $headerTitle = "Documento Vencido Hoy: {$meta['titulo']}";
            $headerSubtitle = "La vigencia del documento concluye hoy (" . ($documento['fecha_vencimiento_fmt'] ?? '-') . ") · Unidad " . ($vehicle['placas'] ?: 'S/P');

            $calloutBg = '#fef2f2';
            $calloutBorder = '#dc2626';
            $calloutBoxBorder = '#fecaca';
            $calloutTitleColor = '#991b1b';
            $calloutTextColor = '#7f1d1d';
            $calloutTitle = "🚨 Vigencia Concluida el Día de Hoy";
            $calloutBody = "El documento de <strong>{$meta['titulo']}</strong> de la unidad <strong>" . e($vehicle['placas'] ?: 'S/P') . "</strong> <strong>vence el día de hoy (" . e($documento['fecha_vencimiento_fmt'] ?? '-') . ")</strong> sin que se haya registrado aún su renovación en el expediente.";

            $statusPillBg = '#fee2e2';
            $statusPillColor = '#991b1b';
            $statusPillBorder = '#fca5a5';
            $statusPillText = 'Vence hoy';
            $ctaBg = '#b91c1c';
            $ctaLabel = 'Registrar Renovación Ahora';
            $cadenceNote = 'A partir del vencimiento, el sistema enviará un recordatorio de seguimiento un día sí y un día no hasta que el documento vigente sea actualizado en el expediente.';
        } else {
            $diasWord = $diasVencido === 1 ? 'día' : 'días';
            $accentStrip = '#7f1d1d';
            $headerBg = '#991b1b';
            $badgeBgHeader = 'rgba(0, 0, 0, 0.30)';
            $badgeLabel = "SEGUIMIENTO DE VENCIDO · HACE " . strtoupper("{$diasVencido} {$diasWord}");
            $headerTitle = "Documento Vencido: {$meta['titulo']}";
            $headerSubtitle = "Sin actualización registrada tras {$diasVencido} {$diasWord} de vencimiento · Unidad " . ($vehicle['placas'] ?: 'S/P');

            $calloutBg = '#fef2f2';
            $calloutBorder = '#dc2626';
            $calloutBoxBorder = '#fecaca';
            $calloutTitleColor = '#991b1b';
            $calloutTextColor = '#7f1d1d';
            $calloutTitle = "🚨 Documento Vencido hace {$diasVencido} {$diasWord}";
            $calloutBody = "El documento de <strong>{$meta['titulo']}</strong> de la unidad <strong>" . e($vehicle['placas'] ?: 'S/P') . "</strong> venció el pasado <strong>" . e($documento['fecha_vencimiento_fmt'] ?? '-') . "</strong> (hace <strong>{$diasVencido} {$diasWord}</strong>) y continúa pendiente de renovación en el expediente vehicular.";

            $statusPillBg = '#fee2e2';
            $statusPillColor = '#991b1b';
            $statusPillBorder = '#fca5a5';
            $statusPillText = "Vencido (hace {$diasVencido} {$diasWord})";
            $ctaBg = '#991b1b';
            $ctaLabel = 'Regularizar Expediente Ahora';
            $cadenceNote = 'Esta alerta de documento vencido se envía de forma automática (un día sí y un día no) al responsable de la unidad y a Coordinación de Compras hasta que se registre el nuevo documento vigente.';
        }
    @endphp

    <div class="email-container" style="max-width: 620px; margin: 0 auto; background-color: #ffffff; color: #1f2937; border-radius: 10px; overflow: hidden; border: 1px solid #d1d5db;">
        <!-- Franja superior de acento -->
        <div style="height: 6px; background-color: {{ $accentStrip }};"></div>

        <!-- Encabezado -->
        <div style="background-color: {{ $headerBg }}; color: #ffffff; padding: 24px 24px 20px 24px;">
            <div style="margin-bottom: 10px;">
                <span style="display: inline-block; background-color: {{ $badgeBgHeader }}; color: #ffffff; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 4px; letter-spacing: 0.5px;">
                    {{ $badgeLabel }}
                </span>
            </div>
            <div style="font-size: 20px; font-weight: 700; line-height: 1.25; color: #ffffff;">
                {{ $headerTitle }}
            </div>
            <div style="font-size: 13px; color: rgba(255,255,255,0.86); margin-top: 6px;">
                {{ $headerSubtitle }}
            </div>
        </div>

        <!-- Cuerpo -->
        <div style="padding: 24px;">
            <p style="margin: 0 0 12px 0; font-size: 14px; color: #1f2937;">
                Estimados
                @if (!empty($nombreResponsable))
                    <strong>{{ $nombreResponsable }}</strong> <span style="color: #6b7280;">(Responsable de unidad)</span> y <strong>Coordinación de Compras</strong>:
                @else
                    <strong>Coordinación de Compras</strong>:
                @endif
            </p>

            <!-- Recuadro de alerta principal -->
            <div style="background-color: {{ $calloutBg }}; border-left: 4px solid {{ $calloutBorder }}; border-top: 1px solid {{ $calloutBoxBorder }}; border-right: 1px solid {{ $calloutBoxBorder }}; border-bottom: 1px solid {{ $calloutBoxBorder }}; border-radius: 6px; padding: 14px 16px; margin: 14px 0 20px 0;">
                <div style="font-size: 14px; font-weight: 700; color: {{ $calloutTitleColor }}; margin-bottom: 5px;">
                    {{ $calloutTitle }}
                </div>
                <div style="font-size: 13px; color: {{ $calloutTextColor }}; line-height: 1.55;">
                    {!! $calloutBody !!}
                </div>
            </div>

            <!-- Sección 1: Detalle del Documento -->
            <div style="font-size: 12px; font-weight: 700; color: #374741; text-transform: uppercase; letter-spacing: 0.4px; border-bottom: 2px solid #e5e7eb; padding-bottom: 6px; margin-bottom: 10px;">
                Datos del Documento en Expediente
            </div>

            <table class="grid-table" width="100%" cellpadding="0" cellspacing="8" style="width: 100%; border-collapse: separate; border-spacing: 8px; margin: 0 -8px 16px -8px;">
                <tr>
                    <td class="grid-cell" width="50%" style="width: 50%; background-color: #f8faf9; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; vertical-align: top;">
                        <div style="font-size: 12px; color: #6b7280; font-weight: 600;">Tipo de Documento</div>
                        <div style="font-size: 14px; color: #111827; font-weight: 700; margin-top: 2px;">
                            {{ $meta['titulo'] }}
                        </div>
                        <div style="margin-top: 6px;">
                            <span style="display: inline-block; background-color: {{ $statusPillBg }}; color: {{ $statusPillColor }}; border: 1px solid {{ $statusPillBorder }}; font-size: 12px; font-weight: 700; padding: 2px 8px; border-radius: 999px;">
                                {{ $statusPillText }}
                            </span>
                        </div>
                    </td>
                    <td class="grid-cell" width="50%" style="width: 50%; background-color: #f8faf9; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; vertical-align: top;">
                        <div style="font-size: 12px; color: #6b7280; font-weight: 600;">{{ $meta['label_vencimiento'] }}</div>
                        <div style="font-size: 15px; color: {{ $isExpiredStage ? '#b91c1c' : '#b45309' }}; font-weight: 700; margin-top: 2px;">
                            {{ $documento['fecha_vencimiento_fmt'] ?: 'No especificada' }}
                        </div>
                        <div style="font-size: 12px; color: #6b7280; margin-top: 4px;">
                            {{ $meta['label_emision'] }}: <strong>{{ $documento['fecha_emision_fmt'] ?: '-' }}</strong>
                        </div>
                    </td>
                </tr>
                <tr>
                    <td class="grid-cell" width="50%" style="width: 50%; background-color: #f8faf9; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; vertical-align: top;">
                        <div style="font-size: 12px; color: #6b7280; font-weight: 600;">{{ $meta['label_folio'] }}</div>
                        <div style="font-size: 13px; color: #1f2937; font-weight: 700; margin-top: 2px;">
                            {{ $documento['folio_o_poliza'] ?: 'No especificado' }}
                        </div>
                    </td>
                    <td class="grid-cell" width="50%" style="width: 50%; background-color: #f8faf9; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; vertical-align: top;">
                        <div style="font-size: 12px; color: #6b7280; font-weight: 600;">{{ $meta['label_detalle'] }}</div>
                        <div style="font-size: 13px; color: #1f2937; font-weight: 700; margin-top: 2px;">
                            {{ $documento['detalle_extra'] ?: 'No especificado' }}
                        </div>
                    </td>
                </tr>
                @if (!empty($documento['observaciones']))
                    <tr>
                        <td colspan="2" style="background-color: #f8faf9; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; vertical-align: top;">
                            <div style="font-size: 12px; color: #6b7280; font-weight: 600;">Observaciones registradas</div>
                            <div style="font-size: 13px; color: #374151; margin-top: 2px;">
                                {{ $documento['observaciones'] }}
                            </div>
                        </td>
                    </tr>
                @endif
            </table>

            <!-- Sección 2: Datos de la Unidad -->
            <div style="font-size: 12px; font-weight: 700; color: #374741; text-transform: uppercase; letter-spacing: 0.4px; border-bottom: 2px solid #e5e7eb; padding-bottom: 6px; margin-bottom: 10px;">
                Información de la Unidad Vehicular
            </div>

            <table class="grid-table" width="100%" cellpadding="0" cellspacing="8" style="width: 100%; border-collapse: separate; border-spacing: 8px; margin: 0 -8px 18px -8px;">
                <tr>
                    <td class="grid-cell" width="50%" style="width: 50%; background-color: #f8faf9; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; vertical-align: top;">
                        <div style="font-size: 12px; color: #6b7280; font-weight: 600;">Placas y Unidad</div>
                        <div style="margin-top: 4px;">
                            <span style="display: inline-block; background-color: #5b6d66; color: #ffffff; font-weight: 700; font-size: 12px; padding: 2px 8px; border-radius: 4px;">
                                {{ $vehicle['placas'] ?: 'S/P' }}
                            </span>
                            <span style="font-size: 13px; font-weight: 700; color: #1f2937; margin-left: 4px;">
                                {{ $vehicle['unidad'] ?: 'Unidad' }}
                            </span>
                        </div>
                        <div style="font-size: 12px; color: #6b7280; margin-top: 5px;">
                            Serie: <strong>{{ $vehicle['serie'] ?: 'N/A' }}</strong>
                        </div>
                    </td>
                    <td class="grid-cell" width="50%" style="width: 50%; background-color: #f8faf9; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; vertical-align: top;">
                        <div style="font-size: 12px; color: #6b7280; font-weight: 600;">Ubicación y Responsable</div>
                        <div style="font-size: 13px; color: #1f2937; font-weight: 700; margin-top: 3px;">
                            {{ $nombreResponsable ?: 'Sin responsable asignado' }}
                        </div>
                        <div style="font-size: 12px; color: #6b7280; margin-top: 4px;">
                            Sucursal: <strong>{{ $vehicle['sucursal'] ?: 'N/A' }}</strong>
                            @if (!empty($vehicle['departamento']))
                                &bull; {{ $vehicle['departamento'] }}
                            @endif
                        </div>
                    </td>
                </tr>
            </table>

            <!-- Botón CTA -->
            <div style="text-align: center; margin: 24px 0 18px 0;">
                <a
                    href="{{ $urlVehicles }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    style="display: inline-block; background-color: {{ $ctaBg }}; color: #ffffff !important; text-decoration: none; font-weight: 700; font-size: 14px; padding: 12px 26px; border-radius: 6px;"
                >
                    {{ $ctaLabel }} &rarr;
                </a>
                <div style="font-size: 12px; color: #6b7280; margin-top: 10px;">
                    Accesos rápidos:
                    <a href="{{ $urlMisUnidades }}" target="_blank" rel="noopener noreferrer" style="color: #5b6d66; text-decoration: underline;">Mis Unidades</a>
                    &bull;
                    <a href="{{ $urlVehicles }}" target="_blank" rel="noopener noreferrer" style="color: #5b6d66; text-decoration: underline;">Módulo de Vehículos</a>
                </div>
            </div>

            <p style="margin: 0; font-size: 12px; color: #6b7280; line-height: 1.5; border-top: 1px solid #e5e7eb; padding-top: 14px;">
                {{ $cadenceNote }}
            </p>
        </div>

        <!-- Pie institucional -->
        <div style="background-color: #f3f5f4; border-top: 1px solid #e5e7eb; padding: 14px 24px; text-align: center;">
            <div style="font-size: 12px; font-weight: 700; color: #4b5563;">
                Corporativo ETBSA &bull; Expediente de Papeleo y Vigencias Vehiculares
            </div>
            <div style="font-size: 12px; color: #6b7280; margin-top: 3px;">
                Notificación automática enviada al empleado responsable de la unidad y a Coordinación de Compras.
            </div>
        </div>
    </div>
</body>

</html>
