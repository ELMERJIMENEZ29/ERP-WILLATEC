<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmpresaConfiguracion;
use Illuminate\Http\Request;

// Consulta y actualiza la configuracion de la empresa.
class EmpresaConfiguracionController extends Controller
{
    // Consulta el detalle de la configuracion de la empresa.
    public function show()
    {
        return response()->json(EmpresaConfiguracion::current());
    }

    // Actualiza la configuracion de la empresa.
    public function update(Request $request)
    {
        $payload = $request->validate([
            'nombre' => 'nullable|string|max:255',
            'ruc' => 'nullable|string|max:20',
            'direccion' => 'nullable|string|max:255',
            'telefono' => 'nullable|string|max:50',
            'correo' => 'nullable|email|max:255',
        ]);

        $configuracion = EmpresaConfiguracion::current();
        $configuracion->update($payload);

        return response()->json([
            'message' => 'Datos de empresa guardados correctamente',
            'empresa' => $configuracion->refresh(),
        ]);
    }
}
