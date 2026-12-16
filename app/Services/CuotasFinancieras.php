<?php

namespace App\Services;

use App\Models\CuentaPorCobrar;
use App\Models\CuentaPorPagar;
use Illuminate\Validation\ValidationException;

class CuotasFinancieras
{
    public static function centavos(mixed $monto): int
    {
        return (int) round((float) $monto * 100);
    }

    public static function normalizar(array $asignaciones): array
    {
        return collect($asignaciones)->map(fn ($fila) => [
            'cuota' => (int) $fila['cuota'], 'monto' => self::centavos($fila['monto']) / 100,
        ])->sortBy('cuota')->values()->all();
    }

    public static function detalle(CuentaPorPagar|CuentaPorCobrar $cuenta): array
    {
        $cuotas = $cuenta->cuotas_explicitas ?? [];
        if ($cuotas === []) {
            return [];
        }
        $movimientos = $cuenta instanceof CuentaPorPagar ? $cuenta->pagos : $cuenta->cobros;
        $historial = [];
        foreach ($movimientos as $movimiento) {
            foreach ($movimiento->asignaciones_cuotas ?? [] as $asignacion) {
                $historial[$asignacion['cuota']][] = [
                    'movimiento_id' => $movimiento->id, 'fecha' => ($movimiento->fecha_pago ?? $movimiento->fecha_cobro)?->toDateString(),
                    'estado' => $movimiento->estado, 'monto' => $asignacion['monto'],
                ];
            }
        }

        return array_map(function ($cuota) use ($historial, $cuenta) {
            $movimientos = $historial[$cuota['numero']] ?? [];
            $abonado = (int) array_sum(array_map(fn ($movimiento) => $movimiento['estado'] === 'registrado'
                ? self::centavos($movimiento['monto']) : 0, $movimientos));
            $saldo = self::centavos($cuota['importe']) - $abonado;

            return [...$cuota, 'abonado' => $abonado / 100, 'saldo' => $saldo / 100, 'movimientos' => $movimientos,
                'estado' => $cuenta->estado === 'anulada' ? 'anulada' : ($saldo === 0 ? 'liquidada' : ($abonado > 0 ? 'parcial' : 'pendiente'))];
        }, $cuotas);
    }

    public static function validar(CuentaPorPagar|CuentaPorCobrar $cuenta, array $datos, float $montoCuenta): array
    {
        $asignaciones = self::normalizar($datos);
        $detalle = collect(self::detalle($cuenta))->keyBy('numero');
        if ($detalle->isEmpty() && $asignaciones === []) {
            return [];
        }
        if ($asignaciones === [] || count(array_unique(array_column($asignaciones, 'cuota'))) !== count($asignaciones)
            || array_sum(array_map(fn ($fila) => self::centavos($fila['monto']), $asignaciones)) !== self::centavos($montoCuenta)) {
            throw ValidationException::withMessages(['asignaciones_cuotas' => 'Distribuye el total del movimiento entre cuotas distintas, en la moneda de la cuenta.']);
        }
        foreach ($asignaciones as $fila) {
            $cuota = $detalle->get($fila['cuota']);
            if (! $cuota || $fila['monto'] <= 0 || self::centavos($fila['monto']) > self::centavos($cuota['saldo'])) {
                throw ValidationException::withMessages(['asignaciones_cuotas' => 'La cuota no existe o el importe excede su saldo.']);
            }
        }

        return $asignaciones;
    }
}
