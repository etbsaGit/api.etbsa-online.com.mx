<?php

namespace App\Http\Requests\OrdenCompra\Vehicle;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class OCGasolinaVehicleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $primerDetalle = is_array($this->input('detalles')) && !empty($this->input('detalles')[0])
            ? $this->input('detalles')[0]
            : [];

        $this->merge([
            'solicitado_por' => $this->input('solicitado_por') ?? $this->input('solicitante_id') ?? null,
            'lts_solicitados' => $this->input('lts_solicitados') ?? $this->input('cantidad') ?? ($primerDetalle['cantidad'] ?? null),
            'km_evento' => $this->input('km_evento') ?? ($primerDetalle['km_evento'] ?? null),
            'notas' => $this->input('notas') ?? $this->input('descripcion') ?? ($primerDetalle['descripcion'] ?? null),
        ]);
    }

    public function rules(): array
    {
        $gasolinaParam = $this->route('gasolina') ?? $this->route('service') ?? $this->route('id');
        $ignoreId = is_object($gasolinaParam) ? $gasolinaParam->id : $gasolinaParam;
        $tipoDestino = $this->input('tipo_destino', 'vehiculo') ?: 'vehiculo';
        $isBidon = $tipoDestino === 'bidon';
        $vehicleId = $isBidon ? null : $this->input('vehicle_id');

        $ultimoKm = 0;
        if (!empty($vehicleId)) {
            $queryGas = DB::table('vehicles_dispersion_gasolina')
                ->where('vehicle_id', $vehicleId);

            if (!empty($ignoreId)) {
                $queryGas->where('id', '!=', $ignoreId);
            }

            $ultimoKmGasolina = (int) $queryGas->max('km_evento');

            $ultimoKmServicios = (int) DB::table('vehicles_detalles_servicio')
                ->join('vehicles_ordenes_servicio', 'vehicles_detalles_servicio.orden_servicio_id', '=', 'vehicles_ordenes_servicio.id')
                ->where('vehicles_ordenes_servicio.vehicle_id', $vehicleId)
                ->max('vehicles_detalles_servicio.km_evento');

            $ultimoKm = max($ultimoKmGasolina, $ultimoKmServicios);
        }

        $existingFotoKmUrl = null;
        if (!empty($ignoreId)) {
            $existingFotoKmUrl = DB::table('vehicles_dispersion_gasolina')
                ->where('id', $ignoreId)
                ->value('foto_km_url');
        }
        $removeFotoKm = filter_var($this->input('remove_foto_km', false), FILTER_VALIDATE_BOOLEAN);
        $hasFotoKm = !empty($this->file('foto_km')) || !empty($this->input('foto_km')) || (!empty($existingFotoKmUrl) && !$removeFotoKm);
        $kmInput = $this->input('km_evento');
        $hasKmEvento = $kmInput !== null && $kmInput !== '';
        $missingEvidence = !$isBidon && (!$hasFotoKm || !$hasKmEvento);

        $noAutorizadoId = DB::table('estatus')
            ->where('tipo_estatus', 'servicio-unidad')
            ->where('nombre', 'No Autorizado')
            ->value('id');

        return [
            'tipo_destino' => ['nullable', 'string', Rule::in(['vehiculo', 'bidon'])],
            'ot' => [$isBidon ? 'required' : 'nullable', 'string', 'max:255'],
            'n_eco' => [$isBidon ? 'required' : 'nullable', 'string', 'max:255'],
            'bidon_id' => $isBidon
                ? ['required', 'integer', 'exists:bidones,id']
                : ['nullable', 'integer', 'exists:bidones,id'],
            'tipo_combustible_id' => ['required', 'integer', 'exists:tipo_combustible,id'],
            'vehicle_id' => $isBidon
                ? ['nullable']
                : [
                    'required',
                    'integer',
                    'exists:vehicles,id',
                    function ($attribute, $value, $fail) use ($ignoreId, $noAutorizadoId) {
                        if (!empty($ignoreId) || empty($value)) {
                            return;
                        }

                        $pendingQuery = DB::table('vehicles_dispersion_gasolina')
                            ->where('vehicle_id', (int) $value)
                            ->where('evidencia_pendiente', true)
                            ->where(function ($q) {
                                $q->where('is_automatica', false)
                                    ->orWhereNull('is_automatica');
                            });

                        if (!empty($noAutorizadoId)) {
                            $pendingQuery->where(function ($q) use ($noAutorizadoId) {
                                $q->where('estatus_id', '!=', (int) $noAutorizadoId)
                                    ->orWhereNull('estatus_id');
                            });
                        }

                        $pending = $pendingQuery->orderByDesc('id')->first(['id', 'km_evento', 'foto_km_url']);
                        if ($pending) {
                            $faltantes = [];
                            if ($pending->km_evento === null) {
                                $faltantes[] = 'kilometraje';
                            }
                            if (empty($pending->foto_km_url)) {
                                $faltantes[] = 'foto del odómetro';
                            }
                            $detalle = !empty($faltantes) ? implode(' y ', $faltantes) : 'evidencia';
                            $fail("No se puede registrar otra solicitud para este vehículo porque la solicitud anterior (#{$pending->id}) tiene pendiente: {$detalle}. Completa primero esa evidencia.");
                        }
                    },
                ],
            'solicitado_por' => ['nullable', 'integer', 'exists:empleados,id'],
            'usuario_final_id' => $isBidon
                ? ['nullable']
                : ['required', 'integer', 'exists:empleados,id'],
            'cargos' => [
                'required',
                'array',
                'min:1',
                function ($attribute, $value, $fail) {
                    if (!is_array($value) || count($value) === 0) {
                        $fail('Debe agregar al menos una sucursal y departamento con cargo.');
                        return;
                    }

                    $total = 0.0;
                    $seenPairs = [];
                    $hasNullDepto = false;
                    $hasNonNullDepto = false;
                    $uniqueSucursalIds = [];

                    foreach ($value as $idx => $cargo) {
                        $sucId = isset($cargo['sucursal_id']) ? (int) $cargo['sucursal_id'] : 0;
                        $deptoId = !empty($cargo['depto_id']) ? (int) $cargo['depto_id'] : null;
                        $pct = isset($cargo['porcentaje']) ? (float) $cargo['porcentaje'] : 0.0;

                        if ($pct <= 0 || $pct > 100) {
                            $fail('Cada cargo debe tener un porcentaje mayor a 0 y menor o igual a 100.');
                            return;
                        }

                        if ($deptoId === null) {
                            $hasNullDepto = true;
                        } else {
                            $hasNonNullDepto = true;
                        }

                        if ($sucId > 0) {
                            $uniqueSucursalIds[$sucId] = true;
                            $pairKey = "{$sucId}-" . ($deptoId ?? 'null');
                            if (isset($seenPairs[$pairKey])) {
                                $fail('No se puede repetir la misma sucursal y departamento en los cargos.');
                                return;
                            }
                            $seenPairs[$pairKey] = true;

                            if ($deptoId !== null) {
                                $belongsToSucursal = DB::table('cargo_a_deptos')
                                    ->where('id', $deptoId)
                                    ->where('sucursal_cargo_id', $sucId)
                                    ->exists();
                                if (!$belongsToSucursal) {
                                    $fail('El departamento seleccionado en el cargo #' . ($idx + 1) . ' no pertenece a la sucursal indicada.');
                                    return;
                                }
                            }
                        }

                        $total += $pct;
                    }

                    if ($hasNullDepto) {
                        if ($hasNonNullDepto) {
                            $fail('No se pueden mezclar cargos sin departamento con cargos con departamento específico.');
                            return;
                        }
                        $totalSucursalesDb = DB::table('cargo_a_sucursales')->count();
                        if ($totalSucursalesDb === 0 || count($uniqueSucursalIds) !== $totalSucursalesDb) {
                            $fail('El departamento solo puede omitirse cuando se seleccionan Todas las Sucursales.');
                            return;
                        }
                    }

                    if (count($value) === 1 && abs($total - 100.0) > 0.01) {
                        $fail('Cuando solo existe un cargo, el porcentaje debe ser 100%.');
                        return;
                    }

                    if (abs($total - 100.0) > 0.01) {
                        $fail('La suma de los porcentajes de los cargos debe ser exactamente 100% (actualmente suma ' . round($total, 2) . '%).');
                    }
                },
            ],
            'cargos.*.sucursal_id' => ['required', 'integer', 'exists:cargo_a_sucursales,id'],
            'cargos.*.depto_id' => ['nullable', 'integer', 'exists:cargo_a_deptos,id'],
            'cargos.*.porcentaje' => ['required', 'numeric', 'gt:0', 'max:100'],
            'lts_solicitados' => ['required', 'integer', 'min:1'],
            'lts_dispersados' => ['nullable', 'integer', 'min:0'],
            'km_evento' => $isBidon
                ? ['nullable']
                : [
                    'nullable',
                    'numeric',
                    'min:0',
                    function ($attribute, $value, $fail) use ($ultimoKm) {
                        if ($value !== null && $value !== '' && $ultimoKm > 0 && (int) $value < $ultimoKm) {
                            $fail(
                                'El kilometraje ingresado (' . number_format((int) $value) . ' km) no puede ser menor al último kilometraje registrado de la unidad (' . number_format($ultimoKm) . ' km).'
                            );
                        }
                    },
                ],
            'fecha_requerida' => ['required', 'date'],
            'recorrido_url' => $isBidon ? ['nullable'] : ['nullable', 'string', 'url'],
            'foto_km' => ['nullable'],
            'remove_foto_km' => ['nullable', 'boolean'],
            'notas' => [
                Rule::requiredIf(fn() => $missingEvidence || (is_array($this->input('manual_notificados_ids')) && count(array_filter($this->input('manual_notificados_ids'))) > 0)),
                'nullable',
                'string',
            ],
            'estatus_id' => ['nullable', 'integer', 'exists:estatus,id'],
            'notificados_ids' => ['nullable', 'array'],
            'notificados_ids.*' => ['integer', 'exists:empleados,id'],
            'manual_notificados_ids' => ['nullable', 'array'],
            'manual_notificados_ids.*' => ['integer', 'exists:empleados,id'],
        ];
    }

    public function messages()
    {
        return [
            'tipo_destino.in' => 'El tipo de destino debe ser vehículo o bidón',
            'bidon_id.required' => 'El bidón es obligatorio',
            'bidon_id.exists' => 'El bidón seleccionado no existe',
            'tipo_combustible_id.required' => 'El tipo de combustible es obligatorio',
            'tipo_combustible_id.exists' => 'El tipo de combustible seleccionado no existe',
            'vehicle_id.required' => 'La unidad / vehículo es obligatoria',
            'vehicle_id.exists' => 'La unidad seleccionada no existe',
            'solicitado_por.exists' => 'El empleado solicitante seleccionado no existe',
            'usuario_final_id.required' => 'El usuario final es obligatorio',
            'usuario_final_id.exists' => 'El usuario final seleccionado no existe',
            'ot.required' => 'La OT es obligatoria para dispersiones a bidón',
            'ot.string' => 'La OT debe ser un texto válido',
            'ot.max' => 'La OT no puede exceder 255 caracteres',
            'n_eco.required' => 'El N° Económico es obligatorio para dispersiones a bidón',
            'n_eco.string' => 'El N° Económico debe ser un texto válido',
            'n_eco.max' => 'El N° Económico no puede exceder 255 caracteres',
            'cargos.required' => 'Debe agregar al menos un cargo (sucursal y departamento)',
            'cargos.array' => 'El formato de los cargos no es válido',
            'cargos.min' => 'Debe agregar al menos un cargo (sucursal y departamento)',
            'cargos.*.sucursal_id.required' => 'Seleccione la sucursal en cada cargo',
            'cargos.*.sucursal_id.exists' => 'La sucursal con cargo seleccionada no existe',
            'cargos.*.depto_id.required' => 'Seleccione el departamento en cada cargo',
            'cargos.*.depto_id.exists' => 'El departamento con cargo seleccionado no existe',
            'cargos.*.porcentaje.required' => 'Indique el porcentaje en cada cargo',
            'cargos.*.porcentaje.numeric' => 'El porcentaje debe ser un valor numérico',
            'cargos.*.porcentaje.gt' => 'El porcentaje debe ser mayor a 0',
            'cargos.*.porcentaje.max' => 'El porcentaje no puede exceder 100%',
            'lts_solicitados.required' => 'Los litros solicitados son obligatorios',
            'lts_solicitados.integer' => 'Los litros solicitados deben ser un número entero',
            'lts_solicitados.min' => 'Los litros solicitados deben ser al menos 1',
            'lts_dispersados.integer' => 'Los litros dispersados deben ser un número entero',
            'lts_dispersados.min' => 'Los litros dispersados no pueden ser negativos',
            'km_evento.required' => 'El kilometraje es obligatorio',
            'km_evento.numeric' => 'El kilometraje debe ser un valor numérico',
            'km_evento.min' => 'El kilometraje no puede ser negativo',
            'fecha_requerida.required' => 'La fecha en que se necesita la dispersión es obligatoria',
            'fecha_requerida.date' => 'Ingrese una fecha válida para la dispersión',
            'recorrido_url.required' => 'La URL del recorrido en Google Maps es obligatoria',
            'recorrido_url.url' => 'Ingrese una URL válida para el recorrido de Google Maps (ej. https://maps.app.goo.gl/...)',
            'foto_km.required' => 'La foto del kilometraje real es obligatoria',
            'notas.required' => 'Debe ingresar una nota o comentario cuando no se adjunta foto del odómetro/kilometraje o cuando selecciona empleados a notificar',
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'Errores de validación',
            'errors'  => $validator->errors()
        ], 422));
    }
}
