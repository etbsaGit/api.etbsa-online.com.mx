<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\ApiController;
use App\Http\Requests\CargoA\StoreSucursalRequest;
use App\Http\Requests\CargoA\StoreDeptoRequest;
use App\Models\CargoADeptos;
use App\Models\CargoASucursales;
use App\Models\Empleado;
use App\Models\VehiclesDispersionCargos;
use Illuminate\Http\Request;

class CargoASucursalDeptoController extends ApiController
{
    // EMPLEADOS
    public function empleados()
    {
        $empleados = Empleado::select('id', 'nombre', 'segundo_nombre', 'apellido_paterno', 'apellido_materno', 'sucursal_id', 'departamento_id', 'fotografia')
            ->with(['sucursal:id,nombre', 'departamento:id,nombre'])
            ->whereHas('estatus', fn($q) => $q->where('nombre', 'Activo'))
            ->orderBy('apellido_paterno')
            ->orderBy('nombre')
            ->get()
            ->each->setAppends(['nombreCompleto', 'picture']);

        return $this->respond($empleados);
    }

    // SUCURSALES
    public function indexSucursales(Request $request)
    {
        $sucursales = CargoASucursales::filter($request->all())
            ->with([
                'encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno',
                'deptos' => fn($q) => $q->orderBy('nombre'),
                'deptos.encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno'
            ])
            ->withCount('deptos')
            ->orderBy('nombre')
            ->paginate($request->integer('per_page', 10));

        return $this->respond($sucursales);
    }

    public function allSucursales()
    {
        $sucursales = CargoASucursales::with([
            'encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno',
            'deptos' => fn($q) => $q->orderBy('nombre'),
            'deptos.encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno'
        ])
            ->orderBy('nombre')
            ->get();

        return $this->respond($sucursales);
    }

    public function storeSucursal(StoreSucursalRequest $request)
    {
        $sucursal = CargoASucursales::create($request->validated());
        $sucursal->load('encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno');

        return $this->respondCreated($sucursal, 'Sucursal creada correctamente');
    }

    public function updateSucursal(StoreSucursalRequest $request, CargoASucursales $sucursal)
    {
        $sucursal->update($request->validated());
        $sucursal->load('encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno');

        return $this->respond($sucursal, 'Sucursal actualizada correctamente');
    }

    public function destroySucursal(CargoASucursales $sucursal)
    {
        if ($sucursal->deptos()->exists()) {
            return $this->respondError(
                'No se puede eliminar esta sucursal porque tiene departamentos asociados',
                422
            );
        }
        if (VehiclesDispersionCargos::where('sucursal_id', $sucursal->id)->exists()) {
            return $this->respondError(
                'No se puede eliminar esta sucursal porque tiene dispersiones de gasolina asociadas.',
                422
            );
        }
        $sucursal->delete();
        return $this->respondSuccess('Sucursal eliminada correctamente');
    }

    // DEPARTAMENTOS POR SUCURSAL
    public function indexDeptos(Request $request, CargoASucursales $sucursal)
    {
        $deptos = $sucursal->deptos()
            ->filter($request->all())
            ->with('encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno')
            ->orderBy('nombre')
            ->get();

        return $this->respond($deptos);
    }

    public function storeDepto(StoreDeptoRequest $request)
    {
        $depto = CargoADeptos::create($request->validated());
        $depto->load('encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno');

        return $this->respondCreated($depto, 'Departamento creado correctamente');
    }

    public function updateDepto(StoreDeptoRequest $request, CargoADeptos $depto)
    {
        $depto->update($request->validated());
        $depto->load('encargado:id,nombre,segundo_nombre,apellido_paterno,apellido_materno');

        return $this->respond($depto, 'Departamento actualizado correctamente');
    }

    public function destroyDepto(CargoADeptos $depto)
    {
        if (VehiclesDispersionCargos::where('depto_id', $depto->id)->exists()) {
            return $this->respondError(
                'No se puede eliminar este departamento porque tiene dispersiones de gasolina asociadas.',
                422
            );
        }
        $depto->delete();

        return $this->respondSuccess('Departamento eliminado correctamente');
    }
}
