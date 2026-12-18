<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cotizacion;
use App\Models\EstadoCotizacion;
use App\Models\InventarioMovimiento;
use App\Models\Licitacion;
use App\Models\OcAtencion;
use App\Models\OcDocumentoAdicional;
use App\Models\OcRecibida;
use App\Models\OcRecibidaItem;
use App\Models\Producto;
use App\Models\ProductoSerie;
use App\Models\User;
use App\Notifications\OcRecibidaRegistradaNotification;
use App\Services\InventarioService;
use App\Services\RequerimientoCompraService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OcRecibidaController extends Controller
{
    public function preview(Cotizacion $cotizacion)
    {
        $cotizacion->load(['cliente', 'estadoCotizacion', 'items.proveedores']);
        $cantidadesRegistradas = $this->cantidadesRegistradasPorItem($cotizacion);

        return response()->json([
            'cotizacion' => [
                'id' => $cotizacion->id,
                'numero' => $cotizacion->numero,
                'cliente_nombre' => $cotizacion->cliente_nombre,
                'cliente_ruc' => $cotizacion->cliente_ruc,
                'fecha_recepcion' => now()->toDateString(),
                'estado_cotizacion_id' => $cotizacion->estado_cotizacion_id,
                'estado_nombre' => $cotizacion->estadoCotizacion?->nombre,
            ],
            'items' => $cotizacion->items
                ->map(function ($item) use ($cantidadesRegistradas): array {
                    $cantidadCotizada = (int) $item->cantidad;
                    $cantidadRegistrada = (int) ($cantidadesRegistradas->get((int) $item->id, 0));
                    $cantidadPendiente = max(0, $cantidadCotizada - $cantidadRegistrada);

                    return [
                        'cotizacion_item_id' => $item->id,
                        'descripcion' => $item->descripcion,
                        'codigo' => $item->codigo,
                        'marca' => $item->marca,
                        'unidad_medida' => $item->unidad_medida,
                        'cantidad_cotizada' => $cantidadCotizada,
                        'cantidad_registrada_oc' => $cantidadRegistrada,
                        'cantidad_pendiente' => $cantidadPendiente,
                        'cantidad_recibida' => $cantidadPendiente,
                        'seleccionado' => $cantidadPendiente > 0,
                        'proveedores' => $item->proveedores,
                    ];
                })
                ->filter(fn (array $item): bool => (int) $item['cantidad_pendiente'] > 0)
                ->values(),
        ]);
    }

    public function index(Request $request)
    {
        $request->validate([
            'search' => 'nullable|string|max:255',
            'estado' => 'nullable|in:pendiente,en_proceso,por_entrega,atendido,cancelado',
            'user_id' => 'nullable|integer|exists:users,id',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = OcRecibida::query()
            ->with([
                'cotizacion:id,numero,titulo',
                'cliente:id,nombre,ruc',
                'usuario:id,nombres,apellidos,email',
                'documentosAdicionales',
            ])
            ->withCount([
                'items as items_total' => fn ($query) => $query->where('seleccionado', true),
                'items as items_comprados' => fn ($query) => $query->where('seleccionado', true)->where('comprado', true),
                'items as items_entregados' => fn ($query) => $query->where('seleccionado', true)->where('entregado', true),
            ]);

        if ($request->filled('estado')) {
            $query->where('estado', $request->estado);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($query) use ($search): void {
                $query->where('numero', 'like', "%{$search}%")
                    ->orWhere('cliente_nombre', 'like', "%{$search}%")
                    ->orWhereHas('cotizacion', fn ($cotizacionQuery) => $cotizacionQuery->where('numero', 'like', "%{$search}%"));
            });
        }

        $summaryQuery = clone $query;
        $summary = [
            'total' => (clone $summaryQuery)->count(),
            'documentos_pendientes' => (clone $summaryQuery)
                ->where(function ($documentQuery): void {
                    $documentQuery
                        ->whereNull('orden_compra_cliente_path')
                        ->orWhereNull('guia_emision_path')
                        ->orWhereNull('factura_path');
                })
                ->count(),
            'atendidas' => (clone $summaryQuery)
                ->where('estado', OcRecibida::ESTADO_ATENDIDO)
                ->count(),
        ];

        return response()->json([
            ...$query->latest()->paginate($request->integer('per_page', 10))->toArray(),
            'summary' => $summary,
        ]);
    }

    public function show(Request $request, OcRecibida $ocRecibida)
    {
        // Recalcula la cobertura al abrir la OC para reflejar entradas, devoluciones
        // y reversiones de Kardex que hayan liberado stock nuevamente.
        $this->sincronizarCompradoConInventario($ocRecibida, $request);

        return response()->json(
            $ocRecibida->load([
                'items.cotizacionItem.proveedores',
                'documentosAdicionales',
                'items.cotizacionItem.producto.series' => fn ($query) => $query
                    ->select(['id', 'producto_id', 'serie', 'factura_numero', 'estado', 'fecha_ingreso', 'fecha_salida', 'oc_recibida_id', 'cotizacion_item_id'])
                    ->where(function ($seriesQuery) use ($ocRecibida): void {
                        $seriesQuery->where('estado', ProductoSerie::ESTADO_DISPONIBLE)
                            ->orWhere('oc_recibida_id', $ocRecibida->id);
                    })
                    ->latest(),
                'cotizacion',
                'cliente',
                'requerimientosCompra:id,oc_recibida_id,estado,numero',
                'requerimientosCompra.items:id,requerimiento_compra_id,oc_recibida_item_id',
                'usuario:id,nombres,apellidos,email',
            ])
        );
    }

    public function updateFechaRecepcion(Request $request, OcRecibida $ocRecibida)
    {
        $this->ensureCanEditOc($request, $ocRecibida);
        $this->ensureOcIsNotCancelled($ocRecibida, 'No se puede editar una OC recibida cancelada.');

        $validated = $request->validate([
            'fecha_recepcion' => 'required|date',
        ]);

        $ocRecibida->update([
            'fecha_recepcion' => $validated['fecha_recepcion'],
        ]);

        return response()->json([
            'message' => 'Fecha de recepción actualizada correctamente.',
            'oc_recibida' => $ocRecibida->refresh(),
        ]);
    }

    public function store(Request $request)
    {
        $this->normalizeBooleanItemFields($request, ['seleccionado']);

        $validated = $request->validate([
            'cotizacion_id' => 'required|exists:cotizaciones,id',
            'fecha_recepcion' => 'nullable|date',
            'observaciones' => 'nullable|string',
            'orden_compra_cliente' => 'nullable|file|mimes:pdf,xml,doc,docx|max:10240',
            'guia_emision' => 'nullable|file|mimes:pdf,xml,doc,docx|max:10240',
            'factura_numero' => \App\Http\Middleware\OcultarDatosFinancierosLogisticos::puedeVerFinanzas($request) ? 'nullable|string|max:100' : 'prohibited',
            'factura' => \App\Http\Middleware\OcultarDatosFinancierosLogisticos::puedeVerFinanzas($request) ? 'nullable|file|mimes:pdf,xml,doc,docx,jpg,jpeg,png|max:10240' : 'prohibited',
            'items' => 'required|array|min:1',
            'items.*.cotizacion_item_id' => 'required|integer|exists:cotizacion_items,id',
            'items.*.seleccionado' => 'required|boolean',
            'items.*.cantidad_recibida' => 'required|integer|min:0',
        ]);

        $cotizacion = Cotizacion::with(['items', 'cliente'])->findOrFail($validated['cotizacion_id']);
        $this->ensureCanCreateOcForCotizacion($request, $cotizacion);

        $selectedItems = collect($validated['items'])
            ->filter(fn (array $item): bool => (bool) $item['seleccionado'] && (int) $item['cantidad_recibida'] > 0);

        if ($selectedItems->isEmpty()) {
            return response()->json([
                'message' => 'Debe seleccionar al menos un item con cantidad recibida mayor a cero.',
            ], 422);
        }

        $ocRecibida = DB::transaction(function () use ($request, $validated, $cotizacion): OcRecibida {
            $ocRecibida = new OcRecibida([
                'cotizacion_id' => $cotizacion->id,
            ]);
            $ocRecibida->numero = $this->generarNumero();
            $ocRecibida->fill([
                'fecha_recepcion' => $validated['fecha_recepcion'] ?? now()->toDateString(),
                'estado' => OcRecibida::ESTADO_PENDIENTE,
                'observaciones' => $validated['observaciones'] ?? null,
                'factura_numero' => $validated['factura_numero'] ?? $ocRecibida->factura_numero,
                'cliente_nombre' => $cotizacion->cliente_nombre,
                'cliente_ruc' => $cotizacion->cliente_ruc,
                'cliente_contacto' => $cotizacion->cliente_contacto,
                'cliente_correo' => $cotizacion->cliente_correo,
                'cliente_id' => $cotizacion->cliente_id,
                'user_id' => $request->user()->id,
            ]);

            if ($request->hasFile('orden_compra_cliente')) {
                $ocRecibida->orden_compra_cliente_path = $this->storeDocumento($request->file('orden_compra_cliente'), 'oc-recibidas');
                $ocRecibida->orden_compra_cliente_nombre_original = $request->file('orden_compra_cliente')->getClientOriginalName();
                $ocRecibida->orden_compra_cliente_uploaded_by = $request->user()?->id;
            }

            if ($request->hasFile('guia_emision')) {
                $ocRecibida->guia_emision_path = $this->storeDocumento($request->file('guia_emision'), 'oc-recibidas');
                $ocRecibida->guia_emision_nombre_original = $request->file('guia_emision')->getClientOriginalName();
                $ocRecibida->guia_emision_uploaded_by = $request->user()?->id;
            }

            if ($request->hasFile('factura')) {
                $ocRecibida->factura_path = $this->storeDocumento($request->file('factura'), 'oc-recibidas/facturas');
                $ocRecibida->factura_nombre_original = $request->file('factura')->getClientOriginalName();
                $ocRecibida->factura_uploaded_by = $request->user()?->id;
            }

            $ocRecibida->save();

            $itemsById = $cotizacion->items->keyBy('id');

            foreach ($validated['items'] as $itemData) {
                $cotizacionItem = $itemsById->get((int) $itemData['cotizacion_item_id']);

                if (! $cotizacionItem) {
                    continue;
                }

                OcRecibidaItem::create([
                    'oc_recibida_id' => $ocRecibida->id,
                    'cotizacion_item_id' => $cotizacionItem->id,
                    'descripcion' => $cotizacionItem->descripcion,
                    'codigo' => $cotizacionItem->codigo,
                    'marca' => $cotizacionItem->marca,
                    'unidad_medida' => $cotizacionItem->unidad_medida,
                    'cantidad_cotizada' => $cotizacionItem->cantidad,
                    // La OC del cliente puede solicitar una cantidad superior a la cotizada.
                    // Se conserva la cantidad real recibida para stock, trazabilidad y futuras consultas.
                    'cantidad_recibida' => (int) $itemData['cantidad_recibida'],
                    'seleccionado' => (bool) $itemData['seleccionado'] && (int) $itemData['cantidad_recibida'] > 0,
                ]);
            }

            $ocRecibida->refresh()->load('items');
            $this->reservarStockOc($ocRecibida->load('items.cotizacionItem'), $request);
            $this->actualizarEstadoOc($ocRecibida);
            $this->actualizarEstadoCotizacion($cotizacion, $ocRecibida);

            return $ocRecibida->refresh()->load(['items', 'cotizacion.estadoCotizacion']);
        });

        $requerimientoAutomatico = $this->generarRequerimientoCompraAutomatico($ocRecibida, $request);
        app(\App\Services\DisponibilidadOcService::class)->evaluar($ocRecibida->id);
        $ocRecibida->refresh();

        $this->notifyAdministrators(new OcRecibidaRegistradaNotification($ocRecibida, $request->user()));

        return response()->json([
            'message' => 'OC RECIBIDA GUARDADA',
            'oc_recibida' => $ocRecibida,
            'requerimiento_compra' => $requerimientoAutomatico,
            'cotizacion' => [
                'id' => $ocRecibida->cotizacion->id,
                'estado' => $ocRecibida->cotizacion->estadoCotizacion?->nombre,
            ],
        ], 201);
    }

    private function generarRequerimientoCompraAutomatico(OcRecibida $ocRecibida, Request $request): ?array
    {
        try {
            $service = app(RequerimientoCompraService::class);

            $requerimiento = $service->generarDesdeOc($ocRecibida, [
                'prioridad' => 'normal',
                'observacion' => "Requerimiento generado automaticamente por faltantes de la OC {$ocRecibida->numero}",
            ], $request);

            return $requerimiento->only(['id', 'numero', 'estado', 'origen_tipo']);
        } catch (ValidationException) {
            return null;
        }
    }

    public function updateItems(Request $request, OcRecibida $ocRecibida)
    {
        $this->ensureCanEditOc($request, $ocRecibida);

        if ($ocRecibida->estado === OcRecibida::ESTADO_CANCELADO) {
            return response()->json([
                'message' => 'No se pueden actualizar items de una OC cancelada.',
            ], 422);
        }

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer|exists:oc_recibida_items,id',
            'items.*.comprado' => 'nullable|boolean',
            'items.*.entregado' => 'required|boolean',
            'items.*.producto_serie_ids' => 'nullable|array',
            'items.*.producto_serie_ids.*' => 'integer|exists:producto_series,id',
        ]);

        $quiereMarcarEntregado = collect($validated['items'])
            ->contains(fn (array $item): bool => (bool) $item['entregado']);

        if (
            $quiereMarcarEntregado &&
            $ocRecibida->atenciones()
                ->where('estado', '!=', OcAtencion::ESTADO_CANCELADO)
                ->exists()
        ) {
            return response()->json([
                'message' => 'La entrega de esta OC ya se gestiona mediante atenciones logisticas.',
            ], 422);
        }

        DB::transaction(function () use ($request, $validated, $ocRecibida): void {
            $this->reservarStockOc($ocRecibida->refresh()->load('items.cotizacionItem'), $request);
            $itemsActuales = $ocRecibida->refresh()->load('items.cotizacionItem')->items->keyBy('id');

            foreach ($validated['items'] as $itemData) {
                $itemActual = $itemsActuales->get((int) $itemData['id']);

                if ((bool) $itemData['entregado'] && ! (bool) $itemActual?->comprado) {
                    throw ValidationException::withMessages([
                        'entregado' => "El item {$itemActual?->descripcion} no puede marcarse como entregado porque aun no tiene stock cubierto o asegurado.",
                    ]);
                }

                if ($itemActual) {
                    $this->sincronizarSeriesItemEntrega($ocRecibida, $itemActual, $itemData);
                }

                $ocRecibida->items()
                    ->whereKey($itemData['id'])
                    ->update([
                        'entregado' => (bool) $itemData['entregado'],
                    ]);
            }

            $this->actualizarEstadoOc($ocRecibida->refresh()->load('items'));
            $ocRecibida->refresh()->load('items.cotizacionItem');

            if ($ocRecibida->estado === OcRecibida::ESTADO_ATENDIDO) {
                $this->registrarSalidaAtendida($ocRecibida, $request, $validated['items']);
                $this->asegurarInventarioOcAtendida($ocRecibida->refresh()->load('items.cotizacionItem', 'cotizacion'), $request);
            }
        });

        $ocRecibida->refresh()->load('items');

        return response()->json([
            'message' => $ocRecibida->estado === OcRecibida::ESTADO_ATENDIDO
                ? 'Items actualizados. OC atendida.'
                : 'Items actualizados.',
            'estado' => $ocRecibida->estado,
            'documentos_completos' => $ocRecibida->documentos_completos,
            'faltantes' => $ocRecibida->documentos_faltantes,
            'items_pendientes_entrega' => $ocRecibida->items
                ->where('seleccionado', true)
                ->where('entregado', false)
                ->pluck('id')
                ->values(),
        ]);
    }

    public function asociarProductoInterno(Request $request, OcRecibida $ocRecibida, OcRecibidaItem $item)
    {
        $this->ensureCanEditOc($request, $ocRecibida);

        if ((int) $item->oc_recibida_id !== (int) $ocRecibida->id) {
            abort(404);
        }

        if ($ocRecibida->estado === OcRecibida::ESTADO_CANCELADO) {
            return response()->json([
                'message' => 'No se puede asociar productos a una OC cancelada.',
            ], 422);
        }

        if ($item->entregado) {
            return response()->json([
                'message' => 'No se puede cambiar la asociacion de un item entregado.',
            ], 422);
        }

        $validated = $request->validate([
            'producto_id' => 'required|integer|exists:productos,id',
        ]);

        $item->loadMissing('cotizacionItem');
        if (! $item->cotizacionItem) {
            return response()->json([
                'message' => 'El item de OC no esta vinculado a un item de cotizacion.',
            ], 422);
        }

        if ($item->cotizacionItem?->producto_id) {
            return response()->json([
                'message' => 'Este item ya esta asociado a un producto interno.',
            ], 422);
        }

        $producto = Producto::query()
            ->whereKey($validated['producto_id'])
            ->where('activo', true)
            ->firstOrFail();

        DB::transaction(function () use ($request, $ocRecibida, $item, $producto): void {
            $item->cotizacionItem->forceFill([
                'producto_id' => $producto->id,
            ])->save();

            $this->reservarStockOc($ocRecibida->refresh()->load('items.cotizacionItem'), $request);
            $this->actualizarEstadoOc($ocRecibida->refresh()->load('items'));
        });

        return response()->json([
            'message' => 'Producto interno asociado. La reserva fue recalculada.',
            'oc_recibida' => $ocRecibida->refresh()->load([
                'items.cotizacionItem.proveedores',
                'items.cotizacionItem.producto.series' => fn ($query) => $query
                    ->select(['id', 'producto_id', 'serie', 'factura_numero', 'estado', 'fecha_ingreso', 'fecha_salida', 'oc_recibida_id', 'cotizacion_item_id'])
                    ->where(function ($seriesQuery) use ($ocRecibida): void {
                        $seriesQuery->where('estado', ProductoSerie::ESTADO_DISPONIBLE)
                            ->orWhere('oc_recibida_id', $ocRecibida->id);
                    })
                    ->latest(),
                'documentosAdicionales',
                'cotizacion',
                'cliente',
            ]),
        ]);
    }

    public function cancelar(Request $request, OcRecibida $ocRecibida)
    {
        $this->ensureCanEditOc($request, $ocRecibida);

        if ($ocRecibida->estado === OcRecibida::ESTADO_ATENDIDO) {
            return response()->json([
                'message' => 'No se puede cancelar una OC atendida porque ya registro salida de inventario.',
            ], 422);
        }

        if ($ocRecibida->estado === OcRecibida::ESTADO_CANCELADO) {
            if ($ocRecibida->cotizacion) {
                $this->actualizarEstadoCotizacion($ocRecibida->cotizacion, $ocRecibida);
            }

            $ocRecibida->refresh()->load(['cotizacion.estadoCotizacion', 'cliente:id,nombre,ruc']);

            return response()->json([
                'message' => 'La OC ya se encuentra cancelada.',
                'estado' => $ocRecibida->estado,
                'cotizacion' => [
                    'id' => $ocRecibida->cotizacion?->id,
                    'estado' => $ocRecibida->cotizacion?->estadoCotizacion?->nombre,
                ],
                'oc_recibida' => $ocRecibida,
            ]);
        }

        DB::transaction(function () use ($request, $ocRecibida): void {
            $ocRecibida->loadMissing('items.cotizacionItem', 'cotizacion');

            $inventarioService = app(InventarioService::class);
            $monedaId = $ocRecibida->cotizacion?->moneda_id;

            foreach ($ocRecibida->items->where('seleccionado', true) as $item) {
                $productoId = $item->cotizacionItem?->producto_id;

                if (! $productoId) {
                    $item->forceFill([
                        'comprado' => false,
                        'entregado' => false,
                    ])->save();

                    continue;
                }

                $salidaKey = "oc-recibida:{$ocRecibida->id}:salida:cotizacion-item:{$item->cotizacion_item_id}";
                if (InventarioMovimiento::query()->where('idempotency_key', $salidaKey)->exists()) {
                    throw ValidationException::withMessages([
                        'oc_recibida' => "No se puede cancelar la OC porque el item {$item->descripcion} ya registro salida de inventario.",
                    ]);
                }

                $reservaKey = "oc-recibida:{$ocRecibida->id}:reserva:cotizacion-item:{$item->cotizacion_item_id}";
                $liberacionKey = "oc-recibida:{$ocRecibida->id}:liberacion-reserva:cotizacion-item:{$item->cotizacion_item_id}";

                if (
                    InventarioMovimiento::query()->where('idempotency_key', $reservaKey)->exists() &&
                    ! InventarioMovimiento::query()->where('idempotency_key', $liberacionKey)->exists()
                ) {
                    $inventarioService->liberarReserva(
                        productoId: (int) $productoId,
                        cantidad: (float) $item->cantidad_recibida,
                        referenciaTipo: 'oc_recibida_cancelada',
                        referenciaId: $ocRecibida->id,
                        origen: 'orden_compra',
                        idempotencyKey: $liberacionKey,
                        createdBy: $request->user()?->id,
                        observacion: "Liberacion de reserva por cancelacion de OC {$ocRecibida->numero}",
                        ipOrigen: $request->ip(),
                        userAgent: $request->userAgent(),
                        monedaId: $monedaId
                    );
                }

                ProductoSerie::query()
                    ->where('producto_id', $productoId)
                    ->where('estado', ProductoSerie::ESTADO_RESERVADO)
                    ->where('oc_recibida_id', $ocRecibida->id)
                    ->where('cotizacion_item_id', $item->cotizacion_item_id)
                    ->update([
                        'estado' => ProductoSerie::ESTADO_DISPONIBLE,
                        'oc_recibida_id' => null,
                        'cotizacion_item_id' => null,
                        'fecha_salida' => null,
                    ]);

                $item->forceFill([
                    'comprado' => false,
                    'entregado' => false,
                ])->save();
            }

            $ocRecibida->forceFill([
                'estado' => OcRecibida::ESTADO_CANCELADO,
            ])->save();

            if ($ocRecibida->cotizacion) {
                $this->actualizarEstadoCotizacion($ocRecibida->cotizacion, $ocRecibida);
            }
        });

        $ocRecibida->refresh()->load(['cotizacion.estadoCotizacion', 'cliente:id,nombre,ruc']);

        return response()->json([
            'message' => 'OC cancelada y reservas liberadas.',
            'estado' => $ocRecibida->estado,
            'cotizacion' => [
                'id' => $ocRecibida->cotizacion?->id,
                'estado' => $ocRecibida->cotizacion?->estadoCotizacion?->nombre,
            ],
            'oc_recibida' => $ocRecibida,
        ]);
    }

    public function documentos(Request $request, OcRecibida $ocRecibida)
    {
        $this->ensureCanUploadDocuments($request, $ocRecibida);
        $this->ensureOcIsNotCancelled($ocRecibida, 'No se pueden subir documentos a una OC cancelada.');

        $request->validate([
            'orden_compra_cliente' => 'nullable|file|mimes:pdf,xml,doc,docx|max:10240',
            'guia_emision' => 'nullable|file|mimes:pdf,xml,doc,docx|max:10240',
            'factura_numero' => \App\Http\Middleware\OcultarDatosFinancierosLogisticos::puedeVerFinanzas($request) ? 'nullable|string|max:100' : 'prohibited',
            'factura' => \App\Http\Middleware\OcultarDatosFinancierosLogisticos::puedeVerFinanzas($request) ? 'nullable|file|mimes:pdf,xml,doc,docx,jpg,jpeg,png|max:10240' : 'prohibited',
            'documentos_adicionales' => 'nullable|array',
            'documentos_adicionales.*' => 'file|mimes:pdf,xml,doc,docx,jpg,jpeg,png,xls,xlsx|max:10240',
        ]);

        if ($request->hasFile('orden_compra_cliente')) {
            $ocRecibida->orden_compra_cliente_path = $this->storeDocumento($request->file('orden_compra_cliente'), 'oc-recibidas');
            $ocRecibida->orden_compra_cliente_nombre_original = $request->file('orden_compra_cliente')->getClientOriginalName();
            $ocRecibida->orden_compra_cliente_uploaded_by = $request->user()?->id;
        }

        if ($request->hasFile('guia_emision')) {
            $ocRecibida->guia_emision_path = $this->storeDocumento($request->file('guia_emision'), 'oc-recibidas');
            $ocRecibida->guia_emision_nombre_original = $request->file('guia_emision')->getClientOriginalName();
            $ocRecibida->guia_emision_uploaded_by = $request->user()?->id;
        }

        if ($request->filled('factura_numero')) {
            $ocRecibida->factura_numero = $request->string('factura_numero')->toString();
        }

        if ($request->hasFile('factura')) {
            $ocRecibida->factura_path = $this->storeDocumento($request->file('factura'), 'oc-recibidas/facturas');
            $ocRecibida->factura_nombre_original = $request->file('factura')->getClientOriginalName();
            $ocRecibida->factura_uploaded_by = $request->user()?->id;
        }

        $ocRecibida->save();
        $this->storeDocumentosAdicionales($request, $ocRecibida);
        $this->actualizarEstadoOc($ocRecibida->refresh()->load('items'));

        return response()->json([
            'message' => 'Documentos actualizados',
            'estado' => $ocRecibida->refresh()->estado,
            'documentos_completos' => $ocRecibida->documentos_completos,
            'faltantes' => $ocRecibida->documentos_faltantes,
            'oc_recibida' => $ocRecibida->refresh()->load('documentosAdicionales'),
        ]);
    }

    public function eliminarDocumento(Request $request, OcRecibida $ocRecibida, string $tipo)
    {
        $this->ensureOcIsNotCancelled($ocRecibida, 'No se pueden eliminar documentos de una OC cancelada.');

        abort_if($tipo === 'factura' && ! \App\Http\Middleware\OcultarDatosFinancierosLogisticos::puedeVerFinanzas($request), 403);

        $column = match ($tipo) {
            'orden_compra_cliente' => 'orden_compra_cliente_path',
            'guia_emision' => 'guia_emision_path',
            'factura' => 'factura_path',
            default => null,
        };
        $uploaderColumn = match ($tipo) {
            'orden_compra_cliente' => 'orden_compra_cliente_uploaded_by',
            'guia_emision' => 'guia_emision_uploaded_by',
            'factura' => 'factura_uploaded_by',
            default => null,
        };

        if (! $column || ! $uploaderColumn) {
            return response()->json(['message' => 'Tipo de documento no valido.'], 422);
        }

        $this->ensureCanDeleteDocumento($request, $ocRecibida, $ocRecibida->{$uploaderColumn});

        if ($ocRecibida->{$column}) {
            Storage::disk('public')->delete($ocRecibida->{$column});
        }

        $ocRecibida->forceFill([$column => null, $uploaderColumn => null])->save();
        $this->actualizarEstadoOc($ocRecibida->refresh()->load('items'));

        return response()->json([
            'message' => 'Documento eliminado',
            'oc_recibida' => $ocRecibida->refresh()->load('documentosAdicionales'),
        ]);
    }

    public function eliminarDocumentoAdicional(Request $request, OcRecibida $ocRecibida, OcDocumentoAdicional $documento)
    {
        $this->ensureOcIsNotCancelled($ocRecibida, 'No se pueden eliminar documentos de una OC cancelada.');
        $this->ensureCanDeleteDocumento($request, $ocRecibida, $documento->created_by);

        if ((int) $documento->oc_recibida_id !== (int) $ocRecibida->id) {
            abort(404);
        }

        Storage::disk('public')->delete($documento->path);
        $documento->delete();

        return response()->json([
            'message' => 'Documento adicional eliminado',
            'oc_recibida' => $ocRecibida->refresh()->load('documentosAdicionales'),
        ]);
    }

    private function actualizarEstadoOc(OcRecibida $ocRecibida): void
    {
        if ($ocRecibida->estado === OcRecibida::ESTADO_CANCELADO) {
            return;
        }

        $items = $ocRecibida->items->where('seleccionado', true);

        if ($items->isEmpty() || $items->where('comprado', true)->isEmpty()) {
            $estado = OcRecibida::ESTADO_PENDIENTE;
        } elseif ($items->where('comprado', false)->isNotEmpty()) {
            $estado = OcRecibida::ESTADO_EN_PROCESO;
        } elseif ($items->where('entregado', false)->isNotEmpty()) {
            $estado = OcRecibida::ESTADO_POR_ENTREGA;
        } else {
            $estado = OcRecibida::ESTADO_ATENDIDO;
        }

        $ocRecibida->update($this->buildOcStatusPayload($ocRecibida, $items, $estado));
    }

    private function reservarStockOc(OcRecibida $ocRecibida, Request $request): void
    {
        if ($ocRecibida->estado === OcRecibida::ESTADO_CANCELADO) {
            return;
        }

        $inventarioService = app(InventarioService::class);
        $ocRecibida->loadMissing(['cotizacion', 'items.cotizacionItem']);
        $monedaId = $ocRecibida->cotizacion?->moneda_id;

        foreach ($ocRecibida->items->where('seleccionado', true) as $item) {
            $productoId = $item->cotizacionItem?->producto_id;
            $idempotencyKey = "oc-recibida:{$ocRecibida->id}:reserva:cotizacion-item:{$item->cotizacion_item_id}";

            if (! $productoId || $item->entregado) {
                $item->forceFill([
                    'comprado' => $productoId
                        ? $this->tieneMovimientoInventario($idempotencyKey)
                        : false,
                ])->save();

                continue;
            }

            $cantidadReservar = (float) $item->cantidad_recibida;
            $producto = Producto::query()->find($productoId);

            if (! $producto) {
                $item->forceFill(['comprado' => false])->save();

                continue;
            }

            $stockDisponible = max(0, (float) $producto->stock_disponible);

            if ($stockDisponible <= 0) {
                $item->forceFill(['comprado' => $this->tieneMovimientoInventario($idempotencyKey)])->save();

                continue;
            }

            $cantidadReservar = min($cantidadReservar, $stockDisponible);

            try {
                $inventarioService->reservarStock(
                    productoId: (int) $productoId,
                    cantidad: $cantidadReservar,
                    referenciaTipo: 'oc_recibida',
                    referenciaId: $ocRecibida->id,
                    origen: 'orden_compra',
                    idempotencyKey: $idempotencyKey,
                    createdBy: $request->user()?->id,
                    observacion: "Reserva por OC recibida {$ocRecibida->numero}",
                    ipOrigen: $request->ip(),
                    userAgent: $request->userAgent(),
                    monedaId: $monedaId
                );

                $item->forceFill(['comprado' => $cantidadReservar >= (float) $item->cantidad_recibida])->save();
            } catch (ValidationException) {
                $item->forceFill(['comprado' => $this->tieneMovimientoInventario($idempotencyKey)])->save();
            }
        }
    }

    /**
     * @param  Collection<int, OcRecibidaItem>  $items
     * @return array<string, string>
     */
    private function buildOcStatusPayload(OcRecibida $ocRecibida, $items, string $estadoLegacy): array
    {
        $payload = ['estado' => $estadoLegacy];

        if (! $this->ocRecibidaTieneEstadosIndependientes()) {
            return $payload;
        }

        $documentosFaltantes = $ocRecibida->documentosFaltantes();
        $itemsSeleccionados = $items->where('seleccionado', true);
        $todosCubiertos = $itemsSeleccionados->isNotEmpty() && $itemsSeleccionados->where('comprado', false)->isEmpty();
        $todosEntregados = $itemsSeleccionados->isNotEmpty() && $itemsSeleccionados->where('entregado', false)->isEmpty();

        $payload['estado_comercial'] = match ($estadoLegacy) {
            OcRecibida::ESTADO_CANCELADO => 'cancelada',
            OcRecibida::ESTADO_ATENDIDO => 'cerrada',
            OcRecibida::ESTADO_EN_PROCESO, OcRecibida::ESTADO_POR_ENTREGA => 'en_atencion',
            default => 'registrada',
        };

        $payload['estado_logistico'] = match (true) {
            $todosEntregados => OcRecibida::ESTADO_LOGISTICO_ENTREGADO,
            $itemsSeleccionados->where('entregado', true)->isNotEmpty() => OcRecibida::ESTADO_LOGISTICO_PARCIAL,
            $todosCubiertos => OcRecibida::ESTADO_LOGISTICO_PREPARANDO,
            default => OcRecibida::ESTADO_LOGISTICO_PENDIENTE,
        };

        $payload['estado_documental'] = $documentosFaltantes === []
            ? OcRecibida::ESTADO_DOCUMENTAL_COMPLETO
            : (count($documentosFaltantes) === 3
                ? OcRecibida::ESTADO_DOCUMENTAL_PENDIENTE
                : OcRecibida::ESTADO_DOCUMENTAL_INCOMPLETO);

        $payload['estado_financiero'] = $ocRecibida->estado_financiero ?: OcRecibida::ESTADO_FINANCIERO_PENDIENTE;

        return $payload;
    }

    private function ocRecibidaTieneEstadosIndependientes(): bool
    {
        static $hasColumns = null;

        if ($hasColumns !== null) {
            return $hasColumns;
        }

        return $hasColumns = Schema::hasColumn('oc_recibidas', 'estado_comercial')
            && Schema::hasColumn('oc_recibidas', 'estado_logistico')
            && Schema::hasColumn('oc_recibidas', 'estado_documental')
            && Schema::hasColumn('oc_recibidas', 'estado_financiero');
    }

    private function tieneMovimientoInventario(string $idempotencyKey): bool
    {
        return InventarioMovimiento::query()
            ->where('idempotency_key', $idempotencyKey)
            ->exists();
    }

    private function sincronizarCompradoConInventario(OcRecibida $ocRecibida, ?Request $request = null): void
    {
        if ($ocRecibida->estado === OcRecibida::ESTADO_CANCELADO) {
            return;
        }

        $inventarioService = app(InventarioService::class);
        $ocRecibida->loadMissing(['cotizacion', 'items.cotizacionItem']);
        $changed = false;

        foreach ($ocRecibida->items->where('seleccionado', true) as $item) {
            $productoId = $item->cotizacionItem?->producto_id;
            $reservaKey = "oc-recibida:{$ocRecibida->id}:reserva:cotizacion-item:{$item->cotizacion_item_id}";
            $compradoReal = $productoId && $this->tieneMovimientoInventario($reservaKey);

            if ($productoId && ! $compradoReal && ! $item->entregado) {
                try {
                    $inventarioService->reservarStock(
                        productoId: (int) $productoId,
                        cantidad: (float) $item->cantidad_recibida,
                        referenciaTipo: 'oc_recibida',
                        referenciaId: $ocRecibida->id,
                        origen: 'orden_compra',
                        idempotencyKey: $reservaKey,
                        createdBy: $request?->user()?->id,
                        observacion: "Reserva automatica por stock disponible para OC recibida {$ocRecibida->numero}",
                        ipOrigen: $request?->ip(),
                        userAgent: $request?->userAgent(),
                        monedaId: $ocRecibida->cotizacion?->moneda_id
                    );

                    $compradoReal = true;
                } catch (ValidationException) {
                    $compradoReal = false;
                }
            }

            if ((bool) $item->comprado === (bool) $compradoReal && ($compradoReal || ! $item->entregado)) {
                continue;
            }

            $item->forceFill([
                'comprado' => (bool) $compradoReal,
                'entregado' => $compradoReal ? (bool) $item->entregado : false,
            ])->save();

            $changed = true;
        }

        if ($changed) {
            $this->actualizarEstadoOc($ocRecibida->refresh()->load('items'));
        }
    }

    private function registrarSalidaAtendida(OcRecibida $ocRecibida, Request $request, array $itemsPayload = []): void
    {
        $inventarioService = app(InventarioService::class);
        $ocRecibida->loadMissing('cotizacion');
        $monedaId = $ocRecibida->cotizacion?->moneda_id;
        $itemsPayloadById = collect($itemsPayload)->keyBy(fn (array $item): int => (int) $item['id']);

        foreach ($ocRecibida->items->where('seleccionado', true) as $item) {
            $productoId = $item->cotizacionItem?->producto_id;
            $itemPayload = $itemsPayloadById->get((int) $item->id, []);
            $productoSerieIds = $itemPayload['producto_serie_ids'] ?? [];

            if (! $productoId) {
                throw ValidationException::withMessages([
                    'producto_id' => "El item {$item->descripcion} no esta asociado a un producto interno de inventario.",
                ]);
            }

            if (empty($productoSerieIds)) {
                $productoSerieIds = $this->seriesReservadasParaItem($ocRecibida, $item);
            }

            $reservaKey = "oc-recibida:{$ocRecibida->id}:reserva:cotizacion-item:{$item->cotizacion_item_id}";
            $liberarReserva = InventarioMovimiento::query()
                ->where('idempotency_key', $reservaKey)
                ->exists();

            $inventarioService->registrarSalidaDesdeReserva(
                productoId: (int) $productoId,
                cantidad: (float) $item->cantidad_recibida,
                referenciaTipo: 'oc_recibida',
                referenciaId: $ocRecibida->id,
                origen: 'orden_compra',
                idempotencyKey: "oc-recibida:{$ocRecibida->id}:salida:cotizacion-item:{$item->cotizacion_item_id}",
                createdBy: $request->user()?->id,
                observacion: "Salida por OC atendida {$ocRecibida->numero}",
                ipOrigen: $request->ip(),
                userAgent: $request->userAgent(),
                documentoTipo: $ocRecibida->factura_path ? 'factura' : 'oc_recibida',
                documentoNumero: $ocRecibida->factura_numero ?: $ocRecibida->numero,
                documentoPath: $ocRecibida->factura_path,
                fechaDocumento: now()->toDateString(),
                monedaId: $monedaId,
                liberarReservaAsociada: $liberarReserva,
                productoSerieIds: $productoSerieIds,
                ocRecibidaId: $ocRecibida->id,
                cotizacionItemId: $item->cotizacion_item_id
            );
        }
    }

    private function asegurarInventarioOcAtendida(OcRecibida $ocRecibida, Request $request): void
    {
        if ($ocRecibida->estado !== OcRecibida::ESTADO_ATENDIDO) {
            return;
        }

        try {
            $this->registrarSalidaAtendida($ocRecibida, $request);
        } catch (ValidationException) {
            return;
        }

        foreach ($ocRecibida->items->where('seleccionado', true) as $item) {
            $productoId = $item->cotizacionItem?->producto_id;

            if (! $productoId) {
                continue;
            }

            $cantidad = (float) $item->cantidad_recibida;
            $salidaKey = "oc-recibida:{$ocRecibida->id}:salida:cotizacion-item:{$item->cotizacion_item_id}";
            $reservaKey = "oc-recibida:{$ocRecibida->id}:reserva:cotizacion-item:{$item->cotizacion_item_id}";

            if (
                ! InventarioMovimiento::query()->where('idempotency_key', $salidaKey)->exists() ||
                ! InventarioMovimiento::query()->where('idempotency_key', $reservaKey)->exists()
            ) {
                continue;
            }

            DB::transaction(function () use ($productoId, $cantidad): void {
                $producto = Producto::query()->lockForUpdate()->find($productoId);

                if (! $producto) {
                    return;
                }

                $stockActual = (float) $producto->stock_actual;
                $stockReservado = (float) $producto->stock_reservado;
                $stockDisponible = (float) $producto->stock_disponible;

                if ($stockReservado < $cantidad || $stockDisponible > 0) {
                    return;
                }

                $producto->stock_actual = $stockActual >= $cantidad
                    ? max(0, $stockActual - $cantidad)
                    : $stockActual;
                $producto->stock_reservado = max(0, $stockReservado - $cantidad);
                $producto->stock_disponible = max(0, (float) $producto->stock_actual - (float) $producto->stock_reservado);
                $producto->stock = (int) round((float) $producto->stock_actual);
                $producto->valor_stock = round((float) $producto->stock_actual * (float) ($producto->costo_promedio ?? 0), 2);
                $producto->save();
            });
        }
    }

    private function sincronizarSeriesItemEntrega(OcRecibida $ocRecibida, OcRecibidaItem $item, array $itemData): void
    {
        $productoId = $item->cotizacionItem?->producto_id;

        if (! $productoId) {
            return;
        }

        $seriesProductoCount = ProductoSerie::query()
            ->where('producto_id', $productoId)
            ->count();

        if ($seriesProductoCount === 0) {
            return;
        }

        $entregado = (bool) $itemData['entregado'];
        $cantidad = (float) $item->cantidad_recibida;
        $ids = collect($itemData['producto_serie_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if (! $entregado) {
            $seriesVendidas = ProductoSerie::query()
                ->where('producto_id', $productoId)
                ->where('estado', ProductoSerie::ESTADO_VENDIDO)
                ->where('oc_recibida_id', $ocRecibida->id)
                ->where('cotizacion_item_id', $item->cotizacion_item_id)
                ->exists();

            if ($seriesVendidas) {
                throw ValidationException::withMessages([
                    'entregado' => 'No puedes desmarcar un item que ya registro salida de series vendidas.',
                ]);
            }

            ProductoSerie::query()
                ->where('producto_id', $productoId)
                ->where('estado', ProductoSerie::ESTADO_RESERVADO)
                ->where('oc_recibida_id', $ocRecibida->id)
                ->where('cotizacion_item_id', $item->cotizacion_item_id)
                ->update([
                    'estado' => ProductoSerie::ESTADO_DISPONIBLE,
                    'oc_recibida_id' => null,
                    'cotizacion_item_id' => null,
                    'fecha_salida' => null,
                ]);

            return;
        }

        if (floor($cantidad) !== $cantidad) {
            throw ValidationException::withMessages([
                'producto_serie_ids' => 'Para productos seriados la cantidad entregada debe ser entera.',
            ]);
        }

        if ($ids->count() !== (int) $cantidad) {
            throw ValidationException::withMessages([
                'producto_serie_ids' => 'Selecciona una serie por cada unidad entregada.',
            ]);
        }

        $series = ProductoSerie::query()
            ->where('producto_id', $productoId)
            ->whereIn('id', $ids->all())
            ->lockForUpdate()
            ->get();

        if ($series->count() !== $ids->count()) {
            throw ValidationException::withMessages([
                'producto_serie_ids' => 'Una o mas series seleccionadas no pertenecen al producto.',
            ]);
        }

        $seriesNoValidas = $series
            ->filter(fn (ProductoSerie $serie): bool => ! (
                $serie->estado === ProductoSerie::ESTADO_DISPONIBLE ||
                (
                    in_array($serie->estado, [ProductoSerie::ESTADO_RESERVADO, ProductoSerie::ESTADO_VENDIDO], true) &&
                    (int) $serie->oc_recibida_id === (int) $ocRecibida->id &&
                    (int) $serie->cotizacion_item_id === (int) $item->cotizacion_item_id
                )
            ))
            ->pluck('serie')
            ->filter()
            ->values();

        if ($seriesNoValidas->isNotEmpty()) {
            throw ValidationException::withMessages([
                'producto_serie_ids' => 'Hay series seleccionadas que ya no estan disponibles: '.$seriesNoValidas->join(', '),
            ]);
        }

        ProductoSerie::query()
            ->where('producto_id', $productoId)
            ->where('estado', ProductoSerie::ESTADO_RESERVADO)
            ->where('oc_recibida_id', $ocRecibida->id)
            ->where('cotizacion_item_id', $item->cotizacion_item_id)
            ->whereNotIn('id', $ids->all())
            ->update([
                'estado' => ProductoSerie::ESTADO_DISPONIBLE,
                'oc_recibida_id' => null,
                'cotizacion_item_id' => null,
                'fecha_salida' => null,
            ]);

        $series
            ->filter(fn (ProductoSerie $serie): bool => $serie->estado !== ProductoSerie::ESTADO_VENDIDO)
            ->each(function (ProductoSerie $serie) use ($ocRecibida, $item): void {
                $serie->forceFill([
                    'estado' => ProductoSerie::ESTADO_RESERVADO,
                    'oc_recibida_id' => $ocRecibida->id,
                    'cotizacion_item_id' => $item->cotizacion_item_id,
                    'fecha_salida' => null,
                ])->save();
            });
    }

    /**
     * @return array<int, int>
     */
    private function seriesReservadasParaItem(OcRecibida $ocRecibida, OcRecibidaItem $item): array
    {
        $productoId = $item->cotizacionItem?->producto_id;

        if (! $productoId) {
            return [];
        }

        return ProductoSerie::query()
            ->where('producto_id', $productoId)
            ->where('oc_recibida_id', $ocRecibida->id)
            ->where('cotizacion_item_id', $item->cotizacion_item_id)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function actualizarEstadoCotizacion(Cotizacion $cotizacion, OcRecibida $ocRecibida): void
    {
        $cotizacion->loadMissing('items');
        $cantidadesRegistradas = $this->cantidadesRegistradasPorItem($cotizacion);
        $itemsCotizados = $cotizacion->items;
        $algunaCantidadRegistrada = $cantidadesRegistradas->sum() > 0;
        $todosCubiertos = $itemsCotizados->isNotEmpty() && $itemsCotizados->every(function ($item) use ($cantidadesRegistradas): bool {
            return (int) ($cantidadesRegistradas->get((int) $item->id, 0)) >= (int) $item->cantidad;
        });

        $estadoNombre = match (true) {
            $todosCubiertos => 'oc_registrada',
            $algunaCantidadRegistrada => 'parcialmente_aprobada',
            default => 'aprobada',
        };

        $estado = EstadoCotizacion::firstOrCreate(['nombre' => $estadoNombre]);
        $cotizacion->update(['estado_cotizacion_id' => $estado->id]);

        if ($estadoNombre === 'oc_registrada') {
            $this->marcarOportunidadesComoGanadas($cotizacion);
        }
    }

    private function cantidadesRegistradasPorItem(Cotizacion $cotizacion)
    {
        return OcRecibidaItem::query()
            ->select('cotizacion_item_id', DB::raw('SUM(cantidad_recibida) as cantidad_registrada'))
            ->where('seleccionado', true)
            ->where('cantidad_recibida', '>', 0)
            ->whereHas('ocRecibida', function ($query) use ($cotizacion): void {
                $query->where('cotizacion_id', $cotizacion->id)
                    ->where('estado', '!=', OcRecibida::ESTADO_CANCELADO);
            })
            ->groupBy('cotizacion_item_id')
            ->pluck('cantidad_registrada', 'cotizacion_item_id')
            ->map(fn ($cantidad): int => (int) $cantidad);
    }

    private function marcarOportunidadesComoGanadas(Cotizacion $cotizacion): void
    {
        Licitacion::whereHas('cotizaciones', function ($query) use ($cotizacion): void {
            $query->where('cotizacion_id', $cotizacion->id);
        })
            ->whereNotIn('estado', ['ganada', 'perdida', 'no_se_realizara', 'vencida'])
            ->get()
            ->each(function (Licitacion $licitacion): void {
                $licitacion->update(['estado' => 'ganada']);
                $licitacion->historial()->create([
                    'fecha' => now('America/Lima'),
                    'usuario' => 'Sistema',
                    'tipo' => 'estado',
                    'descripcion' => 'Oportunidad marcada como ganada por OC registrada en la cotizacion vinculada.',
                ]);
            });
    }

    private function generarNumero(): string
    {
        return 'OCR-'.str_pad((string) (OcRecibida::count() + 1), 6, '0', STR_PAD_LEFT);
    }

    private function ensureCanCreateOcForCotizacion(Request $request, Cotizacion $cotizacion): void
    {
        if ($request->user()->hasAnyRole(['superadmin', 'admin', 'contabilidad', 'logistica'])) {
            return;
        }

        if ((int) $cotizacion->user_id === (int) $request->user()->id) {
            return;
        }

        abort(403, 'Solo el creador de la cotizacion puede asociar la orden de compra.');
    }

    private function ensureCanEditOc(Request $request, OcRecibida $ocRecibida): void
    {
        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        if ((int) $ocRecibida->user_id === (int) $request->user()->id) {
            return;
        }

        abort(403, 'Solo el usuario que registro esta orden de compra puede editarla.');
    }

    private function ensureCanUploadDocuments(Request $request, OcRecibida $ocRecibida): void
    {
        if ($request->user()->hasAnyRole(['superadmin', 'admin', 'contabilidad'])) {
            return;
        }

        if ((int) $ocRecibida->user_id === (int) $request->user()->id) {
            return;
        }

        abort(403, 'No tienes permisos para subir documentos a esta orden de compra.');
    }

    private function ensureOcIsNotCancelled(OcRecibida $ocRecibida, string $message): void
    {
        if ($ocRecibida->estado !== OcRecibida::ESTADO_CANCELADO) {
            return;
        }

        abort(422, $message);
    }

    private function ensureCanDeleteDocumento(Request $request, OcRecibida $ocRecibida, mixed $uploadedBy): void
    {
        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        if (
            $request->user()->hasRole('ventas') &&
            (int) $ocRecibida->user_id === (int) $request->user()->id
        ) {
            return;
        }

        if (
            $request->user()->hasAnyRole(['admin', 'contabilidad']) &&
            $uploadedBy &&
            (int) $uploadedBy === (int) $request->user()->id
        ) {
            return;
        }

        abort(403, 'Solo puedes eliminar documentos que hayas subido.');
    }

    private function storeDocumento(UploadedFile $file, string $directory): string
    {
        return $file->store($directory, 'public');
    }

    private function storeDocumentosAdicionales(Request $request, OcRecibida $ocRecibida): void
    {
        if (! $request->hasFile('documentos_adicionales')) {
            return;
        }

        foreach ($request->file('documentos_adicionales', []) as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $ocRecibida->documentosAdicionales()->create([
                'nombre_original' => $file->getClientOriginalName(),
                'path' => $this->storeDocumento($file, 'oc-recibidas/adicionales'),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'created_by' => $request->user()?->id,
            ]);
        }
    }

    private function normalizeBooleanItemFields(Request $request, array $fields): void
    {
        if (! $request->has('items') || ! is_array($request->input('items'))) {
            return;
        }

        $items = collect($request->input('items'))->map(function ($item) use ($fields) {
            if (! is_array($item)) {
                return $item;
            }

            foreach ($fields as $field) {
                if (! array_key_exists($field, $item)) {
                    continue;
                }

                $normalized = filter_var($item[$field], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($normalized !== null) {
                    $item[$field] = $normalized;
                }
            }

            return $item;
        })->all();

        $request->merge(['items' => $items]);
    }

    private function notifyAdministrators(object $notification): void
    {
        User::role(['superadmin', 'admin', 'contabilidad'])->get()->each->notify($notification);
    }
}
