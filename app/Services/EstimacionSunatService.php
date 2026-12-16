<?php

namespace App\Services;

use App\Models\Comprobante;
use Illuminate\Validation\ValidationException;

class EstimacionSunatService
{
    public function calcular(int $anio, ?int $mes, float $tipoCambio): array
    {
        $grupos = ['venta' => [], 'compra' => [], 'gasto' => []];
        $totales = ['venta' => 0, 'compra' => 0, 'gasto' => 0];
        $convertidos = 0;
        $consulta = Comprobante::query()->with(['moneda', 'notasCredito'])
            ->whereYear('fecha_emision', $anio)->whereIn('tipo_operacion', array_keys($grupos))
            ->where('estado', '!=', Comprobante::ESTADO_ANULADO);
        if ($mes !== null) {
            $consulta->whereMonth('fecha_emision', $mes);
        }

        foreach ($consulta->orderBy('fecha_emision')->orderBy('id')->get() as $comprobante) {
            $moneda = $comprobante->moneda?->codigo;
            if (! in_array($moneda, ['PEN', 'USD'], true)) {
                throw ValidationException::withMessages(['moneda' => "Revisa la moneda del comprobante {$comprobante->serie}-{$comprobante->numero}."]);
            }
            $original = round((float) $comprobante->total, 2);
            $credito = round((float) $comprobante->notasCredito->sum('monto'), 2);
            $neto = round($original - $credito, 2);
            $centavos = (int) round(100 * ($moneda === 'USD' ? $neto / $tipoCambio : $neto));
            $convertidos += (int) ($moneda === 'USD');
            $tipo = $comprobante->tipo_operacion;
            $totales[$tipo] += $centavos;
            $grupos[$tipo][] = [
                'tipo' => $comprobante->tipo_comprobante, 'numero' => "{$comprobante->serie}-{$comprobante->numero}",
                'tercero' => $tipo === 'venta' ? $comprobante->receptor_nombre : $comprobante->emisor_nombre,
                'fecha' => $comprobante->fecha_emision?->toDateString(), 'moneda' => $moneda,
                'original' => $original, 'credito' => $credito, 'pen' => $centavos / 100,
            ];
        }

        return [
            'grupos' => $grupos, 'totales' => array_map(fn ($valor) => $valor / 100, $totales),
            'resultado' => ($totales['venta'] - $totales['compra'] - $totales['gasto']) / 100,
            'egresos' => ($totales['compra'] + $totales['gasto']) / 100,
            'convertidos' => $convertidos, 'tipo_cambio' => $tipoCambio, 'anio' => $anio, 'mes' => $mes,
        ];
    }
}
