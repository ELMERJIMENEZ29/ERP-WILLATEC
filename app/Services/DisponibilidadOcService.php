<?php

namespace App\Services;

use App\Models\InventarioMovimiento;
use App\Models\OcAtencionItem;
use App\Models\OcRecibida;
use App\Models\Producto;
use App\Models\ProductoSerie;
use Illuminate\Support\Facades\DB;

class DisponibilidadOcService
{
    public function __construct(private readonly WorkflowNotificationService $notificaciones) {}

    public function evaluarPorProducto(int $productoId): void
    {
        OcRecibida::query()
            ->whereNotIn('estado', [OcRecibida::ESTADO_ATENDIDO, OcRecibida::ESTADO_CANCELADO])
            ->whereHas('items.cotizacionItem', fn ($items) => $items->where('producto_id', $productoId))
            ->eachById(fn (OcRecibida $orden) => $this->evaluar($orden->id));
    }

    public function evaluar(int $ordenId): void
    {
        DB::transaction(function () use ($ordenId): void {
            $orden = OcRecibida::query()->lockForUpdate()->find($ordenId);
            if (! $orden || in_array($orden->estado, [OcRecibida::ESTADO_ATENDIDO, OcRecibida::ESTADO_CANCELADO], true)) {
                return;
            }

            $orden->load(['items.cotizacionItem', 'items.atencionItems']);
            $demanda = [];
            $reservas = [];
            $sinProducto = false;
            foreach ($orden->items->where('seleccionado', true)->where('entregado', false) as $item) {
                $entregado = $item->atencionItems->where('estado', OcAtencionItem::ESTADO_ENTREGADO)->sum('cantidad_entregada');
                $pendiente = (float) $item->cantidad_recibida - $entregado;
                if ($pendiente <= 0) {
                    continue;
                }
                $id = $item->cotizacionItem?->producto_id;
                if (! $id) {
                    $sinProducto = true;
                    break;
                }
                $demanda[$id] = ($demanda[$id] ?? 0) + $pendiente;
                $reservas[$id][] = [$item->cotizacion_item_id, $entregado, $pendiente];
            }

            $suficiente = ! $sinProducto && $demanda !== [];
            foreach ($demanda as $id => $cantidad) {
                $producto = Producto::find($id);
                if (! $producto) {
                    $suficiente = false;
                    break;
                }
                if (! $producto->controla_stock) {
                    continue;
                }
                $propio = 0;
                foreach ($reservas[$id] as [$itemId, $entregado, $pendiente]) {
                    $propio += min($pendiente, $this->reservaRestante($ordenId, $itemId, $entregado));
                }
                $disponible = (float) $producto->stock_disponible
                    + min((float) $producto->stock_reservado, $propio);
                if ($producto->controla_series) {
                    $series = ProductoSerie::query()->where('producto_id', $id);
                    $libres = (clone $series)->where('estado', ProductoSerie::ESTADO_DISPONIBLE)->count();
                    $propias = $series->where('estado', ProductoSerie::ESTADO_RESERVADO)->where('oc_recibida_id', $ordenId)->count();
                    $disponible = min($disponible, $libres + $propias);
                }
                if ($disponible < $cantidad) {
                    $suficiente = false;
                    break;
                }
            }

            $anterior = $orden->disponibilidad_referencial;
            if ($anterior !== null && (bool) $anterior === $suficiente) {
                return;
            }
            $orden->forceFill(['disponibilidad_referencial' => $suficiente])->save();
            if ($suficiente && $anterior !== null) {
                $this->notificaciones->compras(
                    'Disponibilidad para atención',
                    "La orden {$orden->numero} cuenta con disponibilidad referencial para iniciar su atención. Confirma el stock al preparar la entrega.",
                    "/ordenes-compra/recibidas/{$ordenId}", 'oc_disponibilidad_referencial', ['oc_recibida_id' => $ordenId]
                );
            }
        });
    }

    public function reservaRestante(int $ordenId, int $itemId, float $entregado): float
    {
        $clave = "oc-recibida:{$ordenId}:";
        $item = ":cotizacion-item:{$itemId}";
        $movimientos = InventarioMovimiento::query()->whereIn('idempotency_key', [
            $clave.'reserva'.$item,
            $clave.'liberacion-reserva'.$item,
            $clave.'salida'.$item,
        ])->pluck('cantidad', 'idempotency_key');
        $restante = (float) ($movimientos[$clave.'reserva'.$item] ?? 0)
            - (float) ($movimientos[$clave.'liberacion-reserva'.$item] ?? 0)
            - (float) ($movimientos[$clave.'salida'.$item] ?? 0) - $entregado;
        return max(0, $restante);
    }
}
