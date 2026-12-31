<?php

namespace App\Http\Controllers\Api;

use App\Services\EstimacionSunatService;
use Illuminate\Http\Request;

class EstimacionSunatController
{
    public function __invoke(Request $request, EstimacionSunatService $servicio)
    {
        $datos = $request->validate([
            'anio' => ['required', 'integer', 'between:1900,9999'],
            'mes' => ['nullable', 'integer', 'between:1,12'],
            'tipo_cambio' => ['nullable', 'numeric', 'gt:0', 'decimal:0,6'],
        ]);

        return response()->json([
            ...$servicio->calcular((int) $datos['anio'], isset($datos['mes']) ? (int) $datos['mes'] : null,
                isset($datos['tipo_cambio']) ? (string) $datos['tipo_cambio'] : null),
            'referencial' => true,
            'generado_en' => now('America/Lima')->toIso8601String(),
            'generado_por' => $request->user()->name ?? $request->user()->email,
        ]);
    }
}
