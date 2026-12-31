<?php

namespace App\Services;

use App\Models\Comprobante;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final class EstimacionSunatService
{
    public function calcular(int $anio, ?int $mes, ?string $tipoCambio = null): array
    {
        $grupos = ['venta' => [], 'compra' => [], 'gasto' => []];
        $totales = array_fill_keys(array_keys($grupos), 0);
        $consulta = Comprobante::query()->with(['moneda', 'notasCredito'])
            ->whereYear('fecha_emision', $anio)->whereIn('tipo_operacion', array_keys($grupos))
            ->where('estado', '!=', Comprobante::ESTADO_ANULADO);
        if ($mes !== null) {
            $consulta->whereMonth('fecha_emision', $mes);
        }

        $docs = $consulta->orderBy('fecha_emision')->orderBy('id')->get();
        $fechasUsd = [];
        foreach ($docs as $doc) {
            if (! in_array($doc->moneda?->codigo, ['PEN', 'USD'], true)) {
                throw ValidationException::withMessages(['moneda' => "Revisa la moneda de {$doc->serie}-{$doc->numero}."]);
            }
            if ($doc->moneda->codigo === 'USD') {
                $fechasUsd[$doc->id] = $doc->conversion_pen['fecha_registro'] ?? $doc->created_at?->timezone('America/Lima')->toDateString();
            }
        }
        $historicos = 0;
        foreach ($docs as $doc) {
            $moneda = $doc->moneda->codigo;
            $fecha = $doc->fecha_emision->toDateString();
            $aplicable = $fechasUsd[$doc->id] ?? $fecha;
            $tc = null;
            if ($moneda === 'USD') {
                $tc = $doc->conversion_pen;
                if (! $tc) {
                    if ($tipoCambio === null) {
                        throw ValidationException::withMessages(['tipo_cambio' => "El comprobante histórico {$doc->serie}-{$doc->numero} no tiene TC guardado. Ingresa un TC manual para los históricos."]);
                    }
                    $historicos++;
                    $tc = ['fuente' => 'Manual histórico', 'fecha' => null, 'compra' => null, 'venta' => $tipoCambio];
                }
            }
            $original = BigDecimal::of($doc->total);
            $credito = BigDecimal::zero();
            foreach ($doc->notasCredito as $nota) {
                $credito = $credito->plus($nota->monto);
            }
            $soles = $doc->conversion_pen && $moneda === 'USD'
                ? BigDecimal::of($doc->conversion_pen['total_pen'])
                : $original->multipliedBy($tc['venta'] ?? '1')->toScale(2, RoundingMode::HALF_UP);
            $notaPen = $credito->multipliedBy($tc['venta'] ?? '1')->toScale(2, RoundingMode::HALF_UP);
            $centavos = $soles->minus($notaPen)->multipliedBy(100)->toInt();
            $tipo = $doc->tipo_operacion;
            $totales[$tipo] += $centavos;
            $grupos[$tipo][] = [
                'id' => $doc->id, 'tipo' => $doc->tipo_comprobante, 'numero' => "{$doc->serie}-{$doc->numero}",
                'tercero' => $tipo === 'venta' ? $doc->receptor_nombre : $doc->emisor_nombre,
                'fecha' => $fecha, 'fecha_registro' => $aplicable, 'moneda' => $moneda,
                'original' => $original->toFloat(), 'credito' => $credito->toFloat(), 'pen' => $centavos / 100,
                'tc' => $tc,
            ];
        }

        $egresos = $totales['compra'] + $totales['gasto'];
        $igv = static fn (int $centavos) => BigDecimal::of($centavos)->multipliedBy(18)
            ->dividedBy(118, 0, RoundingMode::HALF_UP)->toInt();
        $ventasIgv = $igv($totales['venta']);
        $egresosIgv = $igv($egresos);

        return [
            'historicos' => $historicos,
            'grupos' => $grupos, 'totales' => array_map(fn ($valor) => $valor / 100, $totales),
            'resultado' => ($ventasIgv - $egresosIgv) / 100, 'egresos' => $egresos / 100,
            'igv_ventas' => $ventasIgv / 100, 'igv_egresos' => $egresosIgv / 100,
            'ventas_sin_igv' => ($totales['venta'] - $ventasIgv) / 100,
            'egresos_sin_igv' => ($egresos - $egresosIgv) / 100,
            'convertidos' => count($fechasUsd), 'tipo_cambio' => $historicos ? $tipoCambio : null, 'anio' => $anio, 'mes' => $mes,
        ];
    }
}
