<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OcultarDatosFinancierosLogisticos
{
    private const CAMPOS = [
        'subtotal_estimado', 'total_estimado', 'total_facturado', 'pendiente_facturacion_estimado',
        'subtotal', 'total', 'igv', 'valor_stock', 'valor_stock_despues',
        'valor_unitario', 'ganancia', 'margen', 'precio_venta', 'precio_unitario', 'importe',
        'saldo_financiero', 'monto_pagado', 'monto_cobrado', 'cuenta_por_pagar', 'cuentas_por_pagar',
        'cuenta_por_cobrar', 'cuentas_por_cobrar', 'comprobantes', 'condicion_pago',
        'factura_proveedor_numero', 'factura_numero', 'xml_path', 'xml_hash',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);
        $usuario = $request->user();
        if (! $respuesta instanceof JsonResponse || ! $respuesta->isSuccessful()
            || $usuario?->can('contabilidad') || $usuario?->can('contabilidad.comprobantes')) {
            return $respuesta;
        }
        $respuesta->setData($this->filtrar($respuesta->getData()));

        return $respuesta;
    }

    private function filtrar(mixed $valor): mixed
    {
        if (is_array($valor)) {
            return array_map(fn ($item) => $this->filtrar($item), $valor);
        }
        if ($valor instanceof \stdClass) {
            foreach ($valor as $campo => $dato) {
                if ($campo === 'total' && isset($valor->current_page, $valor->per_page)) {
                    continue;
                }
                if (in_array($campo, self::CAMPOS, true) || str_starts_with($campo, 'costo_') || str_starts_with($campo, 'detraccion_')) {
                    unset($valor->{$campo});
                } else {
                    $valor->{$campo} = $this->filtrar($dato);
                }
            }
        }

        return $valor;
    }
}
