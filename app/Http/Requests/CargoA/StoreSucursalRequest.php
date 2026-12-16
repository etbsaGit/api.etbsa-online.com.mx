<?php

namespace App\Http\Requests\CargoA;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Exceptions\HttpResponseException;

class StoreSucursalRequest extends FormRequest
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
        $sucursalId = $this->route('sucursal')?->id;
        return [
            'nombre' => ['required', 'string', 'max:255', Rule::unique('cargo_a_sucursales', 'nombre')->ignore($sucursalId)],
            'siglas' => ['required', 'string', Rule::unique('cargo_a_sucursales', 'siglas')->ignore($sucursalId)],
            'encargado_id' => ['required', 'integer', 'exists:empleados,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre de la sucursal es obligatorio.',
            'nombre.unique' => 'Ya existe una sucursal con ese nombre.',
            'siglas.required' => 'Las siglas son obligatorias.',
            'siglas.unique' => 'Ya existe una sucursal con esas siglas.',
            'encargado_id.required' => 'Debe seleccionar un encargado.',
            'encargado_id.exists' => 'El empleado seleccionado no existe',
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
