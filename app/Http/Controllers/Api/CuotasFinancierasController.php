<?php

namespace App\Http\Controllers\Api;

use App\Models\CuentaPorCobrar;
use App\Models\CuentaPorPagar;
use App\Services\CuotasFinancieras;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CuotasFinancierasController
{
    public function __invoke(Request $request, int $cuenta)
    {
        $modelo = $request->routeIs('cuotas.pagar') ? CuentaPorPagar::class : CuentaPorCobrar::class;
        if (! $request->isMethod('POST')) {
            return response()->json(CuotasFinancieras::detalle($modelo::findOrFail($cuenta)));
        }

        $datos = $request->validate([
            'cuotas' => ['required', 'array', 'min:1', 'max:120'],
            'cuotas.*.importe' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'cuotas.*.vencimiento' => ['required', 'date_format:Y-m-d'],
        ]);

        return DB::transaction(function () use ($modelo, $cuenta, $datos) {
            $actual = $modelo::query()->lockForUpdate()->findOrFail($cuenta);
            if ($actual->estado === 'anulada' || (float) $actual->saldo <= 0 || $actual->cuotas_explicitas) {
                throw ValidationException::withMessages(['cuotas' => 'La cuenta debe estar vigente, con saldo y sin un cronograma explícito.']);
            }
            if ($actual instanceof CuentaPorPagar && $actual->cheques()->whereIn('cheques.estado', ['registrado', 'entregado'])->exists()) {
                throw ValidationException::withMessages(['cuotas' => 'Resuelve primero los cheques pendientes de esta cuenta.']);
            }
            $cuotas = [];
            $total = 0;
            foreach (array_values($datos['cuotas']) as $indice => $fila) {
                $importe = CuotasFinancieras::centavos($fila['importe']);
                $total += $importe;
                $cuotas[] = ['numero' => $indice + 1, 'importe' => $importe / 100, 'vencimiento' => $fila['vencimiento']];
            }
            if ($total !== CuotasFinancieras::centavos($actual->saldo)) {
                throw ValidationException::withMessages(['cuotas' => 'La suma del cronograma debe coincidir con el saldo de la cuenta.']);
            }
            $actual->forceFill(['cuotas_explicitas' => $cuotas])->save();
            activity()->performedOn($actual)->withProperties(['cuotas' => $cuotas])->log('cronograma_financiero_creado');

            return response()->json(CuotasFinancieras::detalle($actual), 201);
        });
    }
}
