<?php

namespace App\Services;

use App\Models\InventarioMovimiento;
use App\Models\OcAtencionItem;
use App\Models\OcRecibida;
use App\Models\OcRecibidaItem;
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
            ->whereHas('items.cotizacionItem', fn ($items) => $items->where('producto_id', $productoId)
                ->orWhere(fn ($externo) => $externo->whereNull('producto_id')
                    ->whereHas('productoExterno', fn ($catalogo) => $catalogo->where('producto_id', $productoId))))
            ->eachById(fn (OcRecibida $orden) => $this->evaluar($orden->id));
    }

    public function evaluar(int $ordenId): void
    {
        DB::transaction(function () use ($ordenId): void {
            $orden = OcRecibida::query()->lockForUpdate()->find($ordenId);
            if (! $orden || in_array($orden->estado, [OcRecibida::ESTADO_ATENDIDO, OcRecibida::ESTADO_CANCELADO], true)) {
                return;
            }

            $orden->load(['items.cotizacionItem.productoExterno:id,producto_id', 'items.atencionItems']);
            $demanda = [];
            $reservas = [];
            $sinProducto = false;
            foreach ($orden->items->where('seleccionado', true)->where('entregado', false) as $item) {
                $entregado = $item->atencionItems->where('estado', OcAtencionItem::ESTADO_ENTREGADO)->sum('cantidad_entregada');
                $pendiente = (float) $item->cantidad_recibida - $entregado;
                if ($pendiente <= 0) {
                    continue;
                }
                $id = $item->productoInventarioId();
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
                    $propias = $series->where('estado', ProductoSerie::ESTADO_RESERVADO)->where('oc_recibida_id', $ordenId)->whereIn('cotizacion_item_id', array_column($reservas[$id], 0))->count();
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

    /** La consulta no reserva ni entrega unidades. Las líneas repetidas comparten el mismo saldo libre. */
    public function cargarCobertura(OcRecibida $orden): void
    {
        $orden->loadMissing(['items.cotizacionItem.productoExterno:id,producto_id', 'items.atencionItems']);
        $lineas = $orden->items->where('seleccionado', true)->sortBy('id');
        $ids = $lineas->map(fn ($item) => $item->productoInventarioId())->filter()->unique();
        $productos = Producto::query()->whereIn('id', $ids)
            ->select(['id', 'nombre', 'stock_disponible', 'stock_reservado', 'controla_series', 'controla_stock'])
            ->with(['series' => fn ($q) => $q
                ->select(['id', 'producto_id', 'serie', 'estado', 'fecha_ingreso', 'fecha_salida', 'oc_recibida_id', 'cotizacion_item_id'])
                ->where(fn ($series) => $series->where('estado', ProductoSerie::ESTADO_DISPONIBLE)
                    ->orWhere('oc_recibida_id', $orden->id))
                ->whereDoesntHave('ocAtencionItems', fn ($usos) => $usos->where('estado', OcAtencionItem::ESTADO_PENDIENTE))
                ->orderBy('id')])
            ->get()->keyBy('id');
        $libres = [];
        $suficiente = $lineas->isNotEmpty();
        foreach ($lineas as $item) {
            $id = $item->productoInventarioId();
            $producto = $productos->get($id);
            $entregado = (float) $item->atencionItems->where('estado', OcAtencionItem::ESTADO_ENTREGADO)->sum('cantidad_entregada');
            $preparado = (float) $item->atencionItems->where('estado', OcAtencionItem::ESTADO_PENDIENTE)->sum('cantidad');
            $pendiente = $item->entregado ? 0 : max(0, round((float) $item->cantidad_recibida - $entregado - $preparado, 2));
            $propia = $producto ? min((float) $producto->stock_reservado,
                $this->reservaRestante($orden->id, $item->cotizacion_item_id, $entregado)) : 0;
            $propia = min($pendiente, max(0, $propia - $preparado));
            $libres[$id] ??= max(0, (float) $producto?->stock_disponible);
            $disponible = $libres[$id] + $propia;
            if ($producto) {
                $vista = clone $producto;
                $series = $producto->series->filter(fn ($serie) => $serie->estado === ProductoSerie::ESTADO_DISPONIBLE
                    || (int) $serie->cotizacion_item_id === (int) $item->cotizacion_item_id)->values();
                $vista->setRelation('series', $series);
                $item->cotizacionItem->setRelation('producto', $vista);
                if ($producto->controla_series || $series->isNotEmpty()) {
                    $disponible = min($disponible, $series->whereIn('estado', [
                        ProductoSerie::ESTADO_DISPONIBLE, ProductoSerie::ESTADO_RESERVADO,
                    ])->count());
                }
            }
            $preparable = $orden->estado === OcRecibida::ESTADO_CANCELADO ? 0 : min($pendiente, round($disponible, 2));
            $libres[$id] = max(0, round($libres[$id] - max(0, $preparable - $propia), 2));
            $cubierto = $item->entregado || ($producto && $preparable >= $pendiente);
            $suficiente = $suficiente && $cubierto;
            $item->setAttribute('producto_inventario_id', $id);
            $item->setAttribute('cantidad_preparable', $preparable);
            $item->setAttribute('cantidad_pendiente_preparacion', $pendiente);
            $item->setAttribute('cantidad_reservada_propia', $propia);
            $item->setAttribute('stock_cubierto', $cubierto);
            $item->makeHidden('atencionItems');
            $item->cotizacionItem?->makeHidden('productoExterno');
        }
        $orden->setAttribute('disponibilidad_referencial', $suficiente);
    }

    public function cantidadReservada(int $ordenId, int $itemId): float
    {
        $clave = "oc-recibida:{$ordenId}:reserva:cotizacion-item:{$itemId}";

        return (float) InventarioMovimiento::query()
            ->where(fn ($query) => $query->where('idempotency_key', $clave)
                ->orWhere('idempotency_key', 'like', $clave.':adicional:%'))
            ->sum('cantidad');
    }

    public function reservaRestante(int $ordenId, int $itemId, float $entregado): float
    {
        $clave = "oc-recibida:{$ordenId}:";
        $item = ":cotizacion-item:{$itemId}";
        $movimientos = InventarioMovimiento::query()->whereIn('idempotency_key', [

            $clave.'liberacion-reserva'.$item,
            $clave.'salida'.$item,
        ])->pluck('cantidad', 'idempotency_key');
        $restante = $this->cantidadReservada($ordenId, $itemId)
            - (float) ($movimientos[$clave.'liberacion-reserva'.$item] ?? 0)
            - (float) ($movimientos[$clave.'salida'.$item] ?? 0) - $entregado;
        return max(0, $restante);
    }
}
