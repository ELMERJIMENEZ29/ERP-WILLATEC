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
        'subtotal', 'total', 'igv', 'total_gasto', 'gastos_adicionales', 'descuento', 'porcentaje_descuento', 'valor_stock', 'valor_stock_despues', 'valor_stock_antes', 'valor_movimiento',
        'valor_unitario', 'ganancia', 'margen', 'precio_venta', 'precio_unitario', 'precio_referencial', 'precio_compra', 'importe', 'tipo_cambio',
        'saldo_financiero', 'monto_pagado', 'monto_cobrado', 'cuenta_por_pagar', 'cuentas_por_pagar',
        'cuenta_por_cobrar', 'cuentas_por_cobrar', 'comprobantes', 'condicion_pago',
        'factura_proveedor_numero', 'factura_numero', 'factura_path', 'factura_nombre_original', 'factura_uploaded_by', 'pdf_path', 'archivo_pdf', 'archivo_xml', 'comprobante_pago_path', 'comprobante_pago_uploaded_by', 'importacion_calculo', 'valor_total', 'xml_path', 'xml_hash',
    ];

    public static function puedeVerFinanzas(Request $request): bool
    {
        return $request->user()?->can('contabilidad') || $request->user()?->can('contabilidad.comprobantes');
    }

    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        if (! $respuesta instanceof JsonResponse || ! $respuesta->isSuccessful()
            || self::puedeVerFinanzas($request)) {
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
            $esFactura = ($valor->documento_tipo ?? null) === 'factura'
                || str_contains((string) ($valor->documento_path ?? ''), '/facturas/');
            foreach ($valor as $campo => $dato) {
                if ($esFactura && in_array($campo, ['documento_path', 'documento_numero'], true)) {
                    unset($valor->{$campo});
                    continue;
                }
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
