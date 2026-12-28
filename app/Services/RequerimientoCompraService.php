<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\OcRecibida;
use App\Models\OcRecibidaItem;
use App\Models\RequerimientoCompra;
use App\Models\RequerimientoCompraItem;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RequerimientoCompraService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function crearManual(array $data, Request $request): RequerimientoCompra
    {
        return DB::transaction(function () use ($data, $request): RequerimientoCompra {
            if ($data['origen_tipo'] === RequerimientoCompra::ORIGEN_OC_CLIENTE) {
                $oc = OcRecibida::query()->lockForUpdate()->findOrFail($data['oc_recibida_id']);
                if (in_array($oc->estado, [OcRecibida::ESTADO_CANCELADO, OcRecibida::ESTADO_ATENDIDO], true)
                    || $oc->estado_logistico === OcRecibida::ESTADO_LOGISTICO_ENTREGADO) {
                    throw ValidationException::withMessages(['oc_recibida_id' => 'La OC ya está entregada o cancelada.']);
                }
                $faltantes = $this->calcularFaltantesOc($oc)->keyBy('oc_recibida_item_id');
                foreach ($data['items'] as $index => $linea) {
                    $origen = $faltantes->get($linea['oc_recibida_item_id']);
                    if (!$origen || round((float) $linea['cantidad_requerida'], 2) > round($origen['cantidad_faltante'], 2)) {
                        throw ValidationException::withMessages(["items.$index" => 'La línea no pertenece a la OC o supera el faltante actual. Actualiza la selección.']);
                    }
                    $data['items'][$index] = [...$origen, 'cantidad_requerida' => $linea['cantidad_requerida']];
                }
            } else {
                foreach ($data['items'] as $index => $linea) {
                    unset($data['items'][$index]['cotizacion_item_id']);
                    if (!empty($linea['producto_id'])) {
                        $producto = \App\Models\Producto::where('activo', true)->find($linea['producto_id']);
                        if (!$producto) {
                            throw ValidationException::withMessages(["items.$index.producto_id" => 'Selecciona un producto activo.']);
                        }
                        $data['items'][$index]['descripcion'] = $producto->nombre;
                        $data['items'][$index]['producto_externo_id'] = null;
                    }
                }
            }
            $requerimiento = RequerimientoCompra::create([
                'numero' => $this->generarNumero(),
                'origen_tipo' => $data['origen_tipo'],
                'oc_recibida_id' => $data['oc_recibida_id'] ?? null,
                'estado' => RequerimientoCompra::ESTADO_PENDIENTE,
                'prioridad' => $data['prioridad'] ?? RequerimientoCompra::PRIORIDAD_NORMAL,
                'solicitado_por' => $request->user()?->id,
                'asignado_a' => $data['asignado_a'] ?? null,
                'observacion' => $data['observacion'] ?? null,
            ]);

            foreach ($data['items'] as $itemData) {
                RequerimientoCompraItem::create([
                    'requerimiento_compra_id' => $requerimiento->id,
                    'oc_recibida_item_id' => $itemData['oc_recibida_item_id'] ?? null,
                    'cotizacion_item_id' => $itemData['cotizacion_item_id'] ?? null,
                    'producto_id' => $itemData['producto_id'] ?? null,
                    'producto_externo_id' => $itemData['producto_externo_id'] ?? null,
                    'descripcion' => $itemData['descripcion'],
                    'cantidad_requerida' => (float) $itemData['cantidad_requerida'],
                    'cantidad_comprada' => 0,
                    'cantidad_recibida' => 0,
                    'estado' => RequerimientoCompra::ESTADO_PENDIENTE,
                ]);
            }

            return $requerimiento->refresh()->load($this->relations());
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function generarDesdeOc(OcRecibida $ocRecibida, array $data, Request $request): RequerimientoCompra
    {
        return DB::transaction(function () use ($ocRecibida, $data, $request): RequerimientoCompra {
            $ocRecibida = OcRecibida::query()
                ->lockForUpdate()
                ->with(['items.cotizacionItem.producto', 'items.cotizacionItem.productoExterno'])
                ->findOrFail($ocRecibida->id);

            if ($ocRecibida->estado === OcRecibida::ESTADO_CANCELADO) {
                throw ValidationException::withMessages([
                    'oc_recibida' => 'No se puede generar requerimiento de compra para una OC cancelada.',
                ]);
            }

            $faltantes = $this->calcularFaltantesOc($ocRecibida);

            if ($faltantes->isEmpty()) {
                $activo = $this->requerimientoActivoDeOc($ocRecibida);

                if ($activo) {
                    return $activo->load($this->relations());
                }

                throw ValidationException::withMessages([
                    'items' => 'No hay faltantes reales para generar requerimiento de compra.',
                ]);
            }

            $requerimiento = RequerimientoCompra::create([
                'numero' => $this->generarNumero(),
                'origen_tipo' => RequerimientoCompra::ORIGEN_OC_CLIENTE,
                'oc_recibida_id' => $ocRecibida->id,
                'estado' => RequerimientoCompra::ESTADO_PENDIENTE,
                'prioridad' => $data['prioridad'] ?? RequerimientoCompra::PRIORIDAD_NORMAL,
                'solicitado_por' => $request->user()?->id,
                'asignado_a' => $data['asignado_a'] ?? null,
                'observacion' => $data['observacion'] ?? "Faltantes generados desde OC {$ocRecibida->numero}",
            ]);

            foreach ($faltantes as $faltante) {
                RequerimientoCompraItem::create([
                    'requerimiento_compra_id' => $requerimiento->id,
                    'oc_recibida_item_id' => $faltante['oc_recibida_item_id'],
                    'cotizacion_item_id' => $faltante['cotizacion_item_id'],
                    'producto_id' => $faltante['producto_id'],
                    'producto_externo_id' => $faltante['producto_externo_id'],
                    'descripcion' => $faltante['descripcion'],
                    'cantidad_requerida' => $faltante['cantidad_faltante'],
                    'cantidad_comprada' => 0,
                    'cantidad_recibida' => 0,
                    'estado' => RequerimientoCompra::ESTADO_PENDIENTE,
                ]);
            }

            return $requerimiento->refresh()->load($this->relations());
        });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function calcularFaltantesOc(OcRecibida $ocRecibida): Collection
    {
        app(DisponibilidadOcService::class)->cargarCobertura($ocRecibida);

        return $ocRecibida->items
            ->where('seleccionado', true)
            ->map(function (OcRecibidaItem $item): ?array {
                $solicitado = (float) $item->cantidad_recibida;
                // La cobertura incluye lo preparado y entregado, la reserva propia y el stock libre.
                $pendiente = max(0, round((float) $item->cantidad_pendiente_preparacion - (float) $item->cantidad_preparable, 2));
                if ($pendiente <= 0) {
                    return null;
                }
                $cubierto = round($solicitado - $pendiente, 2);
                $activoPrevio = $this->cantidadEnRequerimientosActivos($item);
                $faltante = max(0, round($pendiente - $activoPrevio, 2));

                if ($faltante <= 0) {
                    return null;
                }

                $cotizacionItem = $item->cotizacionItem;

                return [
                    'oc_recibida_item_id' => $item->id,
                    'cotizacion_item_id' => $item->cotizacion_item_id,
                    'producto_id' => $item->productoInventarioId(),
                    'producto_externo_id' => $cotizacionItem?->producto_externo_id,
                    'descripcion' => $item->descripcion ?: $cotizacionItem?->descripcion ?: 'Item sin descripcion',
                    'cantidad_solicitada' => $solicitado,
                    'cantidad_cubierta' => $cubierto,
                    'cantidad_en_requerimientos_activos' => $activoPrevio,
                    'cantidad_faltante' => $faltante,
                ];
            })
            ->filter()
            ->values();
    }

    private function cantidadEnRequerimientosActivos(OcRecibidaItem $item): float
    {
        return (float) RequerimientoCompraItem::query()
            ->where('oc_recibida_item_id', $item->id)
            ->whereHas('requerimiento', fn ($query) => $query->where('estado', '!=', RequerimientoCompra::ESTADO_CANCELADO))
            ->with(['compraItems' => fn ($consulta) => $consulta->whereHas('compra', fn ($compra) => $compra
                ->whereIn('estado', [Compra::ESTADO_CONFIRMADA, Compra::ESTADO_PARCIALMENTE_RECIBIDA, Compra::ESTADO_RECIBIDA]))])
            ->get()
            ->sum(function (RequerimientoCompraItem $linea): float {
                // La mercadería ya recibida se evalúa en inventario. La compra en tránsito sigue cubriendo la solicitud.
                $enTransito = $linea->compraItems->sum(fn ($compra) => max(0, (float) $compra->cantidad - (float) $compra->cantidad_recibida));
                $porComprar = max(0, (float) $linea->cantidad_requerida - (float) $linea->cantidad_comprada);

                return $porComprar + $enTransito;
            });
    }

    private function requerimientoActivoDeOc(OcRecibida $ocRecibida): ?RequerimientoCompra
    {
        return RequerimientoCompra::query()
            ->where('oc_recibida_id', $ocRecibida->id)
            ->whereIn('estado', RequerimientoCompra::estadosActivos())
            ->latest()
            ->first();
    }

    /**
     * @return array<int, string>
     */
    private function relations(): array
    {
        return [
            'items.ocRecibidaItem',
            'items.cotizacionItem:id,cotizacion_id,costo_base,costo_unitario',
            'items.cotizacionItem.cotizacion:id,moneda_id',
            'items.producto',
            'items.productoExterno:id,descripcion,codigo,marca,costo_base_referencial,moneda_id',
            'ocRecibida',
            'solicitadoPor:id,nombres,apellidos,email',
            'asignadoA:id,nombres,apellidos,email',
        ];
    }

    private function generarNumero(): string
    {
        $maxId = (int) (RequerimientoCompra::query()->max('id') ?? 0);

        do {
            $maxId++;
            $numero = 'REQ-'.str_pad((string) $maxId, 6, '0', STR_PAD_LEFT);
        } while (RequerimientoCompra::query()->where('numero', $numero)->exists());

        return $numero;
    }
}
