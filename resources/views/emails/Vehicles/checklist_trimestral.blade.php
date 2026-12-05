<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>
        @if ($isQuarter)
            Revisión Física Trimestral de Flotillas - T{{ $trimestre }} ({{ $anio }})
        @else
            Checklist Trimestral Pendiente - T{{ $trimestre }} ({{ $anio }})
        @endif
    </title>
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
            max-width: 600px;
            margin: 0 auto;
            background-color: #ffffff;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.08);
            border: 1px solid #d1d5db;
        }

        .docs-grid-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px;
            margin: 0 -8px;
        }

        .docs-grid-cell {
            width: 50%;
            background-color: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            padding: 8px 10px;
            vertical-align: top;
        }

        @media only screen and (max-width: 520px) {
            .docs-grid-cell {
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
        $accentStrip = $isQuarter ? '#3f4f49' : '#d84315';
        $headerBg = '#5b6d66';
        $badgeBgHeader = $isQuarter ? 'rgba(255, 255, 255, 0.18)' : '#d84315';
        $badgeLabel = $isQuarter
            ? "APERTURA DE REVISIÓN · T{$trimestre} ({$anio})"
            : "RECORDATORIO CADA 3 DÍAS · PENDIENTE T{$trimestre} ({$anio})";

        $headerTitle = $isQuarter
            ? 'Revisión Física Trimestral de Flotillas'
            : 'Checklist Trimestral Pendiente de Realizar';

        $headerSubtitle = $isQuarter
            ? "{$ordinalTrimestre} Trimestre {$anio} ({$rangoMeses}) · Corporativo ETBSA"
            : 'Atención requerida · ' . $count . ' ' . ($plural ? 'unidades siguen' : 'unidad sigue') . " sin verificación en T{$trimestre} ({$anio})";

        $statusBadgeBg = $isQuarter ? '#edf2f0' : '#fbe9e7';
        $statusBadgeColor = $isQuarter ? '#3d4d47' : '#bf360c';
        $statusBadgeBorder = $isQuarter ? '#c5d1cc' : '#ffab91';
        $statusBadgeText = $isQuarter ? 'Revisión requerida' : "Sin checklist T{$trimestre}";

        $ctaBg = $isQuarter ? '#5b6d66' : '#d84315';
        $ctaLabel = $isQuarter
            ? 'Ir a Revisión de Flotillas'
            : 'Realizar Checklist Pendiente Ahora';

        $footerExtra = $isQuarter
            ? 'Por favor registra la verificación física de ' . ($plural ? 'tus unidades' : 'tu unidad') . ' lo antes posible para evitar contratiempos en tus solicitudes de combustible.'
            : 'Este recordatorio automático se envía cada 3 días únicamente sobre las unidades que continúan sin checklist en el trimestre actual. Una vez registrada su revisión, dejarás de recibir este aviso.';
    @endphp

    <div class="email-container" style="max-width: 600px; margin: 0 auto; background-color: #ffffff; color: #1f2937; border-radius: 10px; overflow: hidden; border: 1px solid #d1d5db;">
        <!-- Franja superior de acento -->
        <div style="height: 6px; background-color: {{ $accentStrip }};"></div>

        <!-- Encabezado Corporativo -->
        <div style="background-color: {{ $headerBg }}; color: #ffffff; padding: 24px 24px 20px 24px;">
            <div style="margin-bottom: 10px;">
                <span style="display: inline-block; background-color: {{ $badgeBgHeader }}; color: #ffffff; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 4px; letter-spacing: 0.5px;">
                    {{ $badgeLabel }}
                </span>
            </div>
            <div style="font-size: 20px; font-weight: 700; line-height: 1.25; color: #ffffff;">
                {{ $headerTitle }}
            </div>
            <div style="font-size: 13px; color: #e2e8e6; margin-top: 6px;">
                {{ $headerSubtitle }}
            </div>
        </div>

        <!-- Cuerpo del correo -->
        <div style="padding: 24px;">
            <p style="margin: 0 0 12px 0; font-size: 14px; color: #1f2937;">
                Hola, <strong>{{ $nombreEmpleado }}</strong>:
            </p>

            <p style="margin: 0 0 16px 0; font-size: 14px; color: #374151; line-height: 1.6;">
                @if ($isQuarter)
                    @if ($plural)
                        Ha iniciado un <strong>nuevo trimestre ({{ $ordinalTrimestre }} Trimestre {{ $anio }}: {{ $rangoMeses }})</strong>. Te informamos que ya debes realizar la revisión física trimestral (checklist de documentos y placas) de las <strong>{{ $count }} unidades vehiculares</strong> que tienes asignadas bajo tu resguardo:
                    @else
                        Ha iniciado un <strong>nuevo trimestre ({{ $ordinalTrimestre }} Trimestre {{ $anio }}: {{ $rangoMeses }})</strong>. Te informamos que ya debes realizar la revisión física trimestral (checklist de documentos y placas) de la unidad vehicular que tienes asignada bajo tu resguardo:
                    @endif
                @else
                    @if ($plural)
                        Te enviamos este recordatorio porque a la fecha <strong>aún no se ha registrado la revisión física del trimestre actual (T{{ $trimestre }} - {{ $anio }})</strong> de las siguientes <strong>{{ $count }} unidades asignadas</strong> a tu cargo:
                    @else
                        Te enviamos este recordatorio porque a la fecha <strong>aún no se ha registrado la revisión física del trimestre actual (T{{ $trimestre }} - {{ $anio }})</strong> de la siguiente unidad asignada a tu cargo:
                    @endif
                @endif
            </p>

            <!-- Aviso obligatorio del candado de dispersión de gasolina -->
            @if ($isQuarter)
                <div style="background-color: #fff8eb; border-left: 4px solid #d97706; border-top: 1px solid #fde68a; border-right: 1px solid #fde68a; border-bottom: 1px solid #fde68a; border-radius: 6px; padding: 14px 16px; margin: 18px 0;">
                    <div style="font-size: 13px; font-weight: 700; color: #92400e; margin-bottom: 4px;">
                        ⛽ Importante: Requisito para Solicitudes de Dispersión de Gasolina
                    </div>
                    <div style="font-size: 13px; color: #78350f; line-height: 1.5;">
                        Te recordamos que <strong>es obligatorio registrar el checklist del trimestre actual</strong> de {{ $plural ? 'tus unidades asignadas' : 'tu unidad asignada' }} <strong>para poder realizar solicitudes de dispersión de gasolina</strong> en el portal Corporativo ETBSA.
                    </div>
                </div>
            @else
                <div style="background-color: #fef2f2; border-left: 4px solid #d84315; border-top: 1px solid #fecaca; border-right: 1px solid #fecaca; border-bottom: 1px solid #fecaca; border-radius: 6px; padding: 14px 16px; margin: 18px 0;">
                    <div style="font-size: 13px; font-weight: 700; color: #991b1b; margin-bottom: 4px;">
                        ⛽ Solicitudes de Dispersión de Gasolina Bloqueadas sin Checklist
                    </div>
                    <div style="font-size: 13px; color: #7f1d1d; line-height: 1.5;">
                        Recuerda que <strong>debes realizar el checklist trimestral para poder generar solicitudes de dispersión de gasolina</strong>. Mientras {{ $plural ? 'estas unidades continúen' : 'esta unidad continúe' }} sin revisión en el trimestre actual (T{{ $trimestre }} - {{ $anio }}), el sistema mantendrá bloqueada la solicitud de combustible para {{ $plural ? 'ellas' : 'ella' }}.
                    </div>
                </div>
            @endif

            <!-- Tabla de unidades -->
            <div style="font-size: 13px; font-weight: 700; color: #374741; margin-bottom: 8px;">
                @if ($isQuarter)
                    {{ $plural ? "Tus unidades asignadas a revisar en T{$trimestre} ({$anio}):" : "Tu unidad asignada a revisar en T{$trimestre} ({$anio}):" }}
                @else
                    {{ $plural ? "Unidades asignadas aún pendientes de verificación en T{$trimestre} ({$anio}):" : "Unidad asignada aún pendiente de verificación en T{$trimestre} ({$anio}):" }}
                @endif
            </div>

            <div style="border: 1px solid #e5e7eb; border-radius: 8px; overflow: hidden;">
                <table width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; text-align: left;">
                    <thead>
                        <tr style="background-color: #f3f5f4; border-bottom: 1px solid #dce3e0;">
                            <th style="padding: 9px 10px; font-size: 12px; font-weight: 700; color: #4b5563;">Placas</th>
                            <th style="padding: 9px 10px; font-size: 12px; font-weight: 700; color: #4b5563;">Unidad / Serie</th>
                            <th style="padding: 9px 10px; font-size: 12px; font-weight: 700; color: #4b5563; text-align: right;">Estatus</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($vehicles as $idx => $veh)
                            <tr style="border-bottom: {{ $idx < count($vehicles) - 1 ? '1px solid #e5e7eb' : 'none' }}; background-color: {{ $idx % 2 === 1 ? '#f9fafb' : '#ffffff' }};">
                                <td style="padding: 12px 10px; vertical-align: top;">
                                    <span style="display: inline-block; background-color: #5b6d66; color: #ffffff; font-weight: 700; font-size: 12px; padding: 3px 8px; border-radius: 4px; letter-spacing: 0.3px;">
                                        {{ $veh['placas'] ?: 'S/P' }}
                                    </span>
                                </td>
                                <td style="padding: 12px 10px; vertical-align: top;">
                                    <div style="font-weight: 700; color: #1f2937; font-size: 13px;">
                                        {{ $veh['unidad'] ?: 'Unidad' }}
                                    </div>
                                    <div style="color: #6b7280; font-size: 12px; margin-top: 2px;">
                                        Serie: <strong>{{ $veh['serie'] ?: 'N/A' }}</strong>
                                        @if (!empty($veh['sucursal']))
                                            &bull; Suc. {{ $veh['sucursal'] }}
                                        @endif
                                    </div>
                                </td>
                                <td style="padding: 12px 10px; vertical-align: top; text-align: right; white-space: nowrap;">
                                    <span style="display: inline-block; background-color: {{ $statusBadgeBg }}; color: {{ $statusBadgeColor }}; border: 1px solid {{ $statusBadgeBorder }}; font-weight: 700; font-size: 12px; padding: 3px 8px; border-radius: 999px;">
                                        {{ $statusBadgeText }}
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <!-- Elementos físicos del Checklist -->
            <div style="background-color: #f8faf9; border: 1px solid #dce3e0; border-radius: 8px; padding: 14px 16px; margin-top: 18px;">
                <div style="font-size: 13px; font-weight: 700; color: #374741; margin-bottom: 8px;">
                    Elementos físicos a verificar en cada unidad (4/4):
                </div>
                <table class="docs-grid-table" width="100%" cellpadding="0" cellspacing="8" style="width: 100%; border-collapse: separate; border-spacing: 8px; margin: 0 -8px;">
                    <tr>
                        <td class="docs-grid-cell" width="50%" style="width: 50%; background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px; vertical-align: top;">
                            <div style="font-size: 12px; font-weight: 700; color: #1f2937;">✓ 1. Placa delantera</div>
                            <div style="font-size: 12px; color: #6b7280; margin-top: 2px;">Instalada y visible en la unidad</div>
                        </td>
                        <td class="docs-grid-cell" width="50%" style="width: 50%; background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px; vertical-align: top;">
                            <div style="font-size: 12px; font-weight: 700; color: #1f2937;">✓ 2. Placa trasera</div>
                            <div style="font-size: 12px; color: #6b7280; margin-top: 2px;">Instalada y visible en la unidad</div>
                        </td>
                    </tr>
                    <tr>
                        <td class="docs-grid-cell" width="50%" style="width: 50%; background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px; vertical-align: top;">
                            <div style="font-size: 12px; font-weight: 700; color: #1f2937;">✓ 3. Tarjeta de circulación</div>
                            <div style="font-size: 12px; color: #6b7280; margin-top: 2px;">Documento físico en el vehículo</div>
                        </td>
                        <td class="docs-grid-cell" width="50%" style="width: 50%; background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px; vertical-align: top;">
                            <div style="font-size: 12px; font-weight: 700; color: #1f2937;">✓ 4. Verificación vehicular</div>
                            <div style="font-size: 12px; color: #6b7280; margin-top: 2px;">Certificado u holograma físico</div>
                        </td>
                    </tr>
                </table>
            </div>

            <!-- Botón CTA -->
            <div style="text-align: center; margin: 26px 0 18px 0;">
                <a
                    href="{{ $urlPortal }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    style="display: inline-block; background-color: {{ $ctaBg }}; color: #ffffff !important; text-decoration: none; font-weight: 700; font-size: 14px; padding: 12px 26px; border-radius: 6px;"
                >
                    {{ $ctaLabel }} &rarr;
                </a>
                <div style="font-size: 12px; color: #6b7280; margin-top: 10px;">
                    Enlace directo:
                    <a href="{{ $urlPortal }}" target="_blank" rel="noopener noreferrer" style="color: #5b6d66; text-decoration: underline;">
                        {{ $urlPortal }}
                    </a>
                </div>
            </div>

            <p style="margin: 0; font-size: 12px; color: #6b7280; line-height: 1.5; border-top: 1px solid #e5e7eb; padding-top: 14px;">
                {{ $footerExtra }}
            </p>
        </div>

        <!-- Pie institucional -->
        <div style="background-color: #f3f5f4; border-top: 1px solid #e5e7eb; padding: 14px 24px; text-align: center;">
            <div style="font-size: 12px; font-weight: 700; color: #4b5563;">
                Corporativo ETBSA &bull; Control Vehicular y Coordinación de Compras
            </div>
            <div style="font-size: 12px; color: #6b7280; margin-top: 3px;">
                Este es un correo automático. Si alguna unidad listada ya no se encuentra bajo tu resguardo, repórtalo a Coordinación de Compras.
            </div>
        </div>
    </div>
</body>

</html>
