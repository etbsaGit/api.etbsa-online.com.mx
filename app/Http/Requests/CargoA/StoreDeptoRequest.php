<?php

namespace App\Http\Requests\CargoA;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Exceptions\HttpResponseException;

class StoreDeptoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'nombre' => is_string($this->nombre) ? trim($this->nombre) : $this->nombre,
            'siglas' => is_string($this->siglas) ? strtoupper(trim($this->siglas)) : $this->siglas,
        ]);
    }

    public function rules(): array
    {
        $depto = $this->route('depto');
        $sucursalId = $this->input('sucursal_cargo_id', $depto?->sucursal_cargo_id);

        return [
            'sucursal_cargo_id' => ['required', 'integer', 'exists:cargo_a_sucursales,id'],
            'nombre' => [
                'required',
                'string',
                Rule::unique('cargo_a_deptos', 'nombre')->where('sucursal_cargo_id', $sucursalId)->ignore($depto?->id),
            ],
            'siglas' => [
                'required',
                'string',
                Rule::unique('cargo_a_deptos', 'siglas')->where('sucursal_cargo_id', $sucursalId)->ignore($depto?->id)
            ],
            'encargado_id' => ['required', 'integer', 'exists:empleados,id']
        ];
    }

    public function messages(): array
    {
        return [
            'sucursal_cargo_id.required' => 'La sucursal es obligatoria.',
            'sucursal_cargo_id.exists' => 'la sucursal seleccionada no existe',
            'nombre.required' => 'El nombre del departamento es obligatorio.',
            'nombre.unique' => 'Ya existe un departamento con ese nombre en esta sucursal.',
            'siglas.required' => 'Las siglas del departamento son obligatorias.',
            'siglas.unique' => 'Ya existe un departamento con esas siglas en esta sucursal.',
            'encargado_id.required' => 'Debe seleccionar un encargado.',
            'encargado_id.exists' => 'El empleado seleccionado no existe.',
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
