<?php

namespace App\Http\Controllers\Api;

use App\Models\Bidon;
use App\Models\Empleado;
use App\Models\Sucursal;
use App\Models\Departamento;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use App\Http\Controllers\ApiController;

class BidonController extends ApiController
{
    private function optimizeEmpleados($items): void
    {
        $collection = $items instanceof \Illuminate\Support\Collection ? $items : collect([$items]);
        $empAppends = ['nombreCompleto', 'apellidoCompleto'];

        foreach ($collection as $item) {
            if ($item && $item->relationLoaded('responsable') && $item->responsable) {
                $item->responsable->setAppends($empAppends);
            }
        }
    }

    public function index(Request $request)
    {
        $filters = $request->all();
        $perPage = (int) ($request->input('per_page', 10));
        if ($perPage <= 0 || $perPage > 100) {
            $perPage = 10;
        }

        $paginated = Bidon::filter($filters)
            ->with([
                'sucursal:id,nombre',
                'departamento:id,nombre',
                'responsable:id,nombre,segundo_nombre,apellido_paterno,apellido_materno',
            ])
            ->orderBy('id', 'desc')
            ->paginate($perPage);

        $this->optimizeEmpleados($paginated->getCollection());

        return $this->respond($paginated);
    }

    public function getforms()
    {
        $empAppends = ['nombreCompleto', 'apellidoCompleto'];

        $empleados = Empleado::whereHas('estatus', function ($q) {
            $q->where('nombre', 'Activo');
        })
            ->select('id', 'nombre', 'segundo_nombre', 'apellido_paterno', 'apellido_materno')
            ->orderBy('apellido_paterno', 'asc')
            ->get()
            ->each->setAppends($empAppends);

        return $this->respond([
            'sucursales' => Sucursal::orderBy('nombre')->get(['id', 'nombre']),
            'departamentos' => Departamento::orderBy('nombre')->get(['id', 'nombre']),
            'empleados' => $empleados,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'edenred_id' => ['required', 'string', 'max:255'],
            'bidon' => ['required', 'string', 'max:255'],
            'etiqueta' => ['required', 'string', 'max:255'],
            'sucursal_id' => ['required', 'exists:sucursales,id'],
            'departamento_id' => ['required', 'exists:departamentos,id'],
            'responsable_id' => ['nullable', 'exists:empleados,id'],
        ]);

        $bidon = Bidon::create($validated);
        $bidon->load([
            'sucursal:id,nombre',
            'departamento:id,nombre',
            'responsable:id,nombre,segundo_nombre,apellido_paterno,apellido_materno',
        ]);
        $this->optimizeEmpleados($bidon);

        return $this->respond($bidon);
    }

    public function show(Bidon $bidon)
    {
        $bidon->load([
            'sucursal:id,nombre',
            'departamento:id,nombre',
            'responsable:id,nombre,segundo_nombre,apellido_paterno,apellido_materno',
        ]);
        $this->optimizeEmpleados($bidon);

        return $this->respond($bidon);
    }

    public function update(Request $request, Bidon $bidon)
    {
        $validated = $request->validate([
            'edenred_id' => ['required', 'string', 'max:255'],
            'bidon' => ['required', 'string', 'max:255'],
            'etiqueta' => ['required', 'string', 'max:255'],
            'sucursal_id' => ['required', 'exists:sucursales,id'],
            'departamento_id' => ['required', 'exists:departamentos,id'],
            'responsable_id' => ['nullable', 'exists:empleados,id'],
        ]);

        $bidon->update($validated);
        $bidon->load([
            'sucursal:id,nombre',
            'departamento:id,nombre',
            'responsable:id,nombre,segundo_nombre,apellido_paterno,apellido_materno',
        ]);
        $this->optimizeEmpleados($bidon);

        return $this->respond($bidon);
    }

    public function destroy(Bidon $bidon)
    {
        try {
            $bidon->delete();
        } catch (QueryException $e) {
            return response()->json([
                'message' => 'No se puede eliminar este bidón porque ya tiene dispersiones de gasolina asociadas.',
            ], 422);
        }

        return $this->respond([
            'message' => 'Bidón eliminado correctamente.',
        ]);
    }
}
