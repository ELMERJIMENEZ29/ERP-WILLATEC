<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Cotizacion;
use App\Models\CotizacionCostosAdicional;
use App\Models\CotizacionHistorial;
use App\Models\CotizacionItem;
use App\Models\CotizacionItemDestino;
use App\Models\CotizacionItemProveedor;
use App\Models\CotizacionModificacion;
use App\Models\CotizacionVersion;
use App\Models\EmpresaConfiguracion;
use App\Models\EstadoCotizacion;
use App\Models\EstadoCotizacionItem;
use App\Models\Licitacion;
use App\Models\Moneda;
use App\Models\Plantilla;
use App\Models\Plataforma;
use App\Models\Producto;
use App\Models\ProductoExterno;
use App\Models\Proveedor;
use App\Models\User;
use App\Notifications\CotizacionAprobadaNotification;
use App\Notifications\CotizacionEnviadaRevisionNotification;
use App\Notifications\CotizacionModificacionAprobadaNotification;
use App\Notifications\CotizacionModificacionAutoaprobadaNotification;
use App\Notifications\CotizacionModificacionEnRevisionNotification;
use App\Notifications\CotizacionModificacionRechazadaNotification;
use App\Notifications\CotizacionModificacionSolicitadaNotification;
use App\Notifications\CotizacionRechazadaNotification;
use App\Notifications\LicitacionCotizacionListaNotification;
use App\Services\CotizacionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Gestiona cotizaciones, partidas, revisiones, versiones y exportaciones.
class CotizacionController extends Controller
{
    private const BUSINESS_TIMEZONE = 'America/Lima';

    private const PLANTILLA_IDS_CON_IGV = [3, 5];

    private const PLANTILLA_IDS_CON_REGLA_IGV = [1, 2, 3, 4, 5];

    private const FORMAS_PAGO = [
        'AL CONTADO',
        'CRÉDITO A 7 DÍAS',
        'CRÉDITO A 5 DÍAS',
        'CRÉDITO 15 DÍAS',
        'CRÉDITO 30 DÍAS',
    ];

    protected CotizacionService $service;

    public function __construct(CotizacionService $service)
    {
        $this->service = $service;
    }

    private function notifySuperadmins(object $notification): void
    {
        User::role('superadmin')->get()->each->notify($notification);
    }

    private function notifyLicitacionUsersIfLinked(Cotizacion $cotizacion): void
    {
        $licitaciones = Licitacion::whereHas('cotizaciones', function ($query) use ($cotizacion): void {
            $query->where('cotizacion_id', $cotizacion->id);
        })->get();

        if ($licitaciones->isEmpty()) {
            return;
        }

        $users = User::role(['licitacion', 'superadmin'])->get();

        foreach ($licitaciones as $licitacion) {
            $licitacion->historial()->create([
                'fecha' => now('America/Lima'),
                'usuario' => 'Sistema',
                'tipo' => 'cotizacion',
                'descripcion' => 'Cotizacion '.$cotizacion->numero.' aprobada y lista para descargar desde el detalle de la oportunidad.',
            ]);

            $users->each->notify(new LicitacionCotizacionListaNotification($licitacion, $cotizacion));
        }
    }

    private function plantillaIncluyeIgv(?int $plantillaId): ?bool
    {
        if (! $plantillaId) {
            return null;
        }

        if (in_array($plantillaId, self::PLANTILLA_IDS_CON_REGLA_IGV, true)) {
            return in_array($plantillaId, self::PLANTILLA_IDS_CON_IGV, true);
        }

        $incluyeIgv = Plantilla::whereKey($plantillaId)->value('incluye_igv');

        return $incluyeIgv === null ? null : (bool) $incluyeIgv;
    }

    private function normalizarDescriptorPlantilla(?Plantilla $plantilla): string
    {
        if (! $plantilla) {
            return '';
        }

        $descriptor = implode(' ', array_filter([
            $plantilla->nombre,
            $plantilla->formato_pdf,
        ]));

        return strtoupper(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $descriptor) ?: '');
    }

    private function esPlantillaAlquilerId(?int $plantillaId): bool
    {
        if (! $plantillaId) {
            return false;
        }

        $descriptor = $this->normalizarDescriptorPlantilla(Plantilla::find($plantillaId));

        return str_contains($descriptor, 'ALQUILER')
            || (str_contains($descriptor, 'GSD')
                && (str_contains($descriptor, 'ESTADO') || str_contains($descriptor, 'PRIVADO')));
    }

    private function monedaIdParaPlantilla(int $plantillaId, int $monedaIdSolicitada): int
    {
        if (! $this->esPlantillaAlquilerId($plantillaId)) {
            return $monedaIdSolicitada;
        }

        return (int) (Moneda::where('codigo', 'PEN')->value('id') ?? $monedaIdSolicitada);
    }

    /**
     * @return array{precio_venta: float, subtotal: float, costo_total: float, ganancia: float}
     */
    private function calcularValoresInicialesItem(
        float $costoBase,
        float $margen,
        int $cantidad,
        ?int $periodoMeses,
        bool $esAlquiler
    ): array {
        $precioVentaBase = $margen < 100
            ? $costoBase / (1 - ($margen / 100))
            : $costoBase;
        $precioVenta = $precioVentaBase;
        $precioVenta = round($precioVenta, 2);
        $costoBaseRedondeado = round($costoBase, 2);
        $subtotal = round($cantidad * $precioVenta * ($esAlquiler ? max(0, (int) $periodoMeses) : 1), 2);
        $costoTotal = round($cantidad * $costoBaseRedondeado, 2);

        return [
            'precio_venta' => $precioVenta,
            'subtotal' => $subtotal,
            'costo_total' => $costoTotal,
            'ganancia' => round($subtotal - $costoTotal, 2),
        ];
    }

    // =========================
    // COTIZACIONES
    // =========================

    public function ejecutivos(): \Illuminate\Http\JsonResponse
    {
        $ejecutivos = User::query()
            ->where('activo', true)
            ->whereHas('roles', function ($query): void {
                $query->whereIn('name', ['ventas', 'superadmin']);
            })
            ->with('roles:id,name')
            ->orderBy('nombres')
            ->orderBy('apellidos')
            ->get(['id', 'nombres', 'apellidos', 'email', 'activo']);

        return response()->json($ejecutivos);
    }

    // Lista cotizaciones.
    public function index(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'per_page' => 'nullable|integer|min:1|max:100',
            'fecha_desde' => 'nullable|date',
            'fecha_hasta' => 'nullable|date|after_or_equal:fecha_desde',
            'pendiente_revision' => 'nullable|boolean',
        ]);
        $query = Cotizacion::with([
            'cliente',
            'estadoCotizacion',
            'user',
            'delegado',
            'delegadoCotizacion',
            'items.destinosEntrega',
        ])
            ->withCount('items')
            ->withCount([
                'modificaciones as modificaciones_pendientes_count' => fn ($query) => $query
                    ->where('estado', CotizacionModificacion::ESTADO_EN_REVISION),
            ]);

        if ($request->filled('cliente_id')) {
            $query->where('cliente_id', $request->cliente_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('numero', 'like', "%{$search}%")
                    ->orWhere('titulo', 'like', "%{$search}%")
                    ->orWhereHas('cliente', function ($clienteQuery) use ($search) {
                        $clienteQuery->where('nombre', 'like', "%{$search}%")
                            ->orWhere('ruc', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->boolean('pendiente_revision')) {
            $query->where(function ($pendingQuery) {
                $pendingQuery->where('estado_cotizacion_id', 2)
                    ->orWhereHas('modificaciones', function ($modificacionQuery) {
                        $modificacionQuery->where('estado', CotizacionModificacion::ESTADO_EN_REVISION);
                    });
            });
        } elseif ($request->filled('estado_cotizacion_id')) {
            $query->where('estado_cotizacion_id', $request->estado_cotizacion_id);
        }

        if ($request->filled('fecha_desde')) {
            $query->whereDate('fecha', '>=', $request->date('fecha_desde')->toDateString());
        }

        if ($request->filled('fecha_hasta')) {
            $query->whereDate('fecha', '<=', $request->date('fecha_hasta')->toDateString());
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        $cotizaciones = $query
            ->latest()
            ->paginate($request->integer('per_page', 10));

        if ($this->shouldHideProfitability($request)) {
            $cotizaciones->getCollection()->each(
                fn (Cotizacion $cotizacion) => $this->hideCotizacionProfitability($cotizacion)
            );
        }

        return response()->json($cotizaciones);
    }

    public function resumenPendientesRevision(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'fecha_desde' => 'nullable|date',
            'fecha_hasta' => 'nullable|date|after_or_equal:fecha_desde',
        ]);
        $cotizacionesQuery = Cotizacion::query();

        if ($request->filled('cliente_id')) {
            $cotizacionesQuery->where('cliente_id', $request->cliente_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $cotizacionesQuery->where(function ($q) use ($search) {
                $q->where('numero', 'like', "%{$search}%")
                    ->orWhere('titulo', 'like', "%{$search}%")
                    ->orWhereHas('cliente', function ($clienteQuery) use ($search) {
                        $clienteQuery->where('nombre', 'like', "%{$search}%")
                            ->orWhere('ruc', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('fecha_desde')) {
            $cotizacionesQuery->whereDate('fecha', '>=', $request->date('fecha_desde')->toDateString());
        }

        if ($request->filled('fecha_hasta')) {
            $cotizacionesQuery->whereDate('fecha', '<=', $request->date('fecha_hasta')->toDateString());
        }

        if ($request->filled('user_id')) {
            $cotizacionesQuery->where('user_id', $request->integer('user_id'));
        }

        $modificacionesPendientes = CotizacionModificacion::where('estado', CotizacionModificacion::ESTADO_EN_REVISION)
            ->whereIn('cotizacion_id', $cotizacionesQuery->select('id'))
            ->count();

        return response()->json([
            'modificaciones_pendientes' => $modificacionesPendientes,
        ]);
    }

    // Consulta el detalle de cotizaciones.
    public function show(Request $request, $id)
    {
        $cotizacion = Cotizacion::with([
            'cliente',
            'items.producto',
            'items.productoExterno',
            'items.proveedores',
            'items.destinosEntrega',
            'costosAdicionales',
            'estadoCotizacion',
            'historial.estadoAnterior',
            'historial.estadoNuevo',
            'historial.usuario',
            'user',
            'delegado',
            'delegadoCotizacion',
        ])->find($id);

        if (! $cotizacion) {
            return response()->json([
                'message' => 'Cotización no encontrada',
            ], 404);
        }

        if ($this->shouldHideProfitability($request)) {
            $this->hideCotizacionProfitability($cotizacion);
        }

        return response()->json($cotizacion);
    }

    // Registra cotizaciones.
    public function store(Request $request)
    {
        $request->validate([
            'oportunidad_id' => 'required|integer|exists:licitaciones,id',
            'cliente_id' => 'required|exists:clientes,id',
            'plantilla_id' => 'required|exists:plantillas,id',
            'titulo' => 'required|string',
            'modo_distribucion' => 'nullable|in:POR_ITEM,POR_CANTIDAD',
            'moneda_id' => 'required|exists:monedas,id',
            'delegado_id' => 'nullable|exists:users,id',
            'delegado_cotizacion_id' => 'nullable|exists:users,id',
            'validez_dias' => 'nullable|integer|min:1|max:365',
            'forma_pago' => 'nullable|in:'.implode(',', self::FORMAS_PAGO),
            'adelanto' => 'sometimes|boolean',
            'adelanto_porcentaje' => 'nullable|numeric|min:0.01|max:99.99',
            'cuota_mensual' => 'sometimes|boolean',
            'cuota_mensual_meses' => 'nullable|integer|min:1|max:120',
            'entrega_provincia' => 'sometimes|boolean',
            'entrega_destino' => 'nullable|string|max:150',
            'entrega_multidestino' => 'sometimes|boolean',
            'cliente_contacto' => 'nullable|string|max:255',
        ]);

        if ($request->filled('delegado_id') && ! $request->user()->hasRole('superadmin')) {
            abort(403, 'Solo superadmin puede delegar la aprobación.');
        }

        $this->ensureSalesUser($request->integer('delegado_id') ?: null);
        $this->ensureSalesOrSuperadminUser($request->integer('delegado_cotizacion_id') ?: null);

        $numero = $this->service->generarNumero();
        $cliente = Cliente::findOrFail($request->cliente_id);
        $monedaId = $this->monedaIdParaPlantilla($request->integer('plantilla_id'), $request->integer('moneda_id'));

        $cotizacion = Cotizacion::create([
            'numero' => $numero,
            'fecha' => $this->todayBusinessDate(),
            'titulo' => $request->titulo ?? 'Cotizacion'.$numero,
            'tipo_cambio' => 1, // luego lo conectamos a API
            'validez_dias' => $request->integer('validez_dias') ?: 10,
            'forma_pago' => $request->forma_pago ?? 'CRÉDITO 30 DÍAS',
            'adelanto' => $request->boolean('adelanto'),
            'adelanto_porcentaje' => $request->boolean('adelanto')
                ? $request->input('adelanto_porcentaje')
                : null,
            'cuota_mensual' => $request->boolean('cuota_mensual'),
            'cuota_mensual_meses' => max(1, min($request->integer('cuota_mensual_meses') ?: 12, 120)),
            'entrega_provincia' => $request->boolean('entrega_provincia'),
            'entrega_destino' => $request->boolean('entrega_provincia')
                ? $request->input('entrega_destino')
                : null,
            'entrega_multidestino' => $request->boolean('entrega_multidestino'),

            'cliente_id' => $cliente->id,
            'plantilla_id' => $request->plantilla_id,
            'user_id' => $request->user()->id,
            'moneda_id' => $monedaId,
            'delegado_id' => $request->delegado_id,
            'delegado_cotizacion_id' => $request->delegado_cotizacion_id,

            'modo_distribucion' => $request->modo_distribucion ?? 'POR_ITEM',

            'subtotal' => 0,
            'igv' => 0,
            'total' => 0,

            // SNAPSHOT
            'cliente_nombre' => $cliente->nombre,
            'cliente_ruc' => $cliente->ruc,
            'cliente_contacto' => $request->cliente_contacto,
            'cliente_telefono' => $cliente->telefono,
            'cliente_correo' => $cliente->correo,

            // estado inicial (IMPORTANTE)
            'estado_cotizacion_id' => $this->estadoCotizacionId('borrador'),
        ]);

        return response()->json([
            'message' => 'Cotización creada correctamente',
            'cotizacion' => $cotizacion,
        ], 201);
    }

    // Actualiza cotizaciones.
    public function update(Request $request, int $id)
    {
        $cotizacion = Cotizacion::findOrFail($id);

        $request->validate([
            'cliente_id' => 'required|exists:clientes,id',
            'plantilla_id' => 'required|exists:plantillas,id',
            'moneda_id' => 'required|exists:monedas,id',
            'modo_distribucion' => 'required|string',
            'delegado_id' => 'nullable|exists:users,id',
            'delegado_cotizacion_id' => 'nullable|exists:users,id',
            'forma_pago' => 'nullable|in:'.implode(',', self::FORMAS_PAGO),
            'adelanto' => 'sometimes|boolean',
            'adelanto_porcentaje' => 'nullable|numeric|min:0.01|max:99.99',
            'cuota_mensual' => 'sometimes|boolean',
            'cuota_mensual_meses' => 'nullable|integer|min:1|max:120',
            'entrega_provincia' => 'sometimes|boolean',
            'entrega_destino' => 'nullable|string|max:150',
            'entrega_multidestino' => 'sometimes|boolean',
            'cliente_contacto' => 'nullable|string|max:255',
            'comentario' => 'nullable|string|max:1000',
        ]);

        $hasDelegadoKey = array_key_exists('delegado_id', $request->all());
        $hasDelegadoCotizacionKey = array_key_exists('delegado_cotizacion_id', $request->all());
        $requestedDelegadoId = $hasDelegadoKey
            ? ($request->filled('delegado_id') ? $request->integer('delegado_id') : null)
            : $cotizacion->delegado_id;
        $isChangingDelegado = $requestedDelegadoId !== ($cotizacion->delegado_id ? (int) $cotizacion->delegado_id : null);

        if ($isChangingDelegado && ! $request->user()->hasRole('superadmin')) {
            abort(403, 'Solo superadmin puede delegar la aprobación.');
        }

        if ($cotizacion->delegado_id && $isChangingDelegado) {
            abort(403, 'El delegado ya fue asignado para esta cotización y no puede cambiarse.');
        }

        $delegadoId = $requestedDelegadoId;
        $delegadoCotizacionId = $hasDelegadoCotizacionKey
            ? $request->delegado_cotizacion_id
            : $cotizacion->delegado_cotizacion_id;

        $this->ensureCanEditCotizacion($request, $cotizacion);
        $this->ensureSalesUser($delegadoId);
        $this->ensureSalesOrSuperadminUser($delegadoCotizacionId);

        $estadoAnterior = (int) $cotizacion->estado_cotizacion_id;

        DB::transaction(function () use ($request, $cotizacion, $delegadoId, $delegadoCotizacionId, $estadoAnterior) {
            $cliente = Cliente::findOrFail($request->cliente_id);
            $monedaId = $this->monedaIdParaPlantilla($request->integer('plantilla_id'), $request->integer('moneda_id'));

            $cotizacion->update([
                'cliente_id' => $cliente->id,
                'cliente_nombre' => $cliente->nombre,
                'cliente_ruc' => $cliente->ruc,
                'cliente_contacto' => $request->has('cliente_contacto')
                    ? $request->cliente_contacto
                    : $cotizacion->cliente_contacto,
                'cliente_telefono' => $cliente->telefono,
                'cliente_correo' => $cliente->correo,
                'plantilla_id' => $request->plantilla_id,
                'moneda_id' => $monedaId,
                'modo_distribucion' => $request->modo_distribucion,
                'delegado_id' => $delegadoId,
                'delegado_cotizacion_id' => $delegadoCotizacionId,
                'forma_pago' => $request->forma_pago ?? $cotizacion->forma_pago,
                'adelanto' => $request->boolean('adelanto'),
                'adelanto_porcentaje' => $request->boolean('adelanto')
                    ? $request->input('adelanto_porcentaje')
                    : null,
                'cuota_mensual' => $request->boolean('cuota_mensual'),
                'cuota_mensual_meses' => max(1, min($request->integer('cuota_mensual_meses') ?: 12, 120)),
                'entrega_provincia' => $request->boolean('entrega_provincia'),
                'entrega_destino' => $request->boolean('entrega_provincia')
                    ? $request->input('entrega_destino')
                    : null,
                'entrega_multidestino' => $request->boolean('entrega_multidestino'),
            ]);

            $this->service->recalcular($cotizacion);
            $this->reenviarSiEstabaRechazada($request, $cotizacion, $estadoAnterior);
        });

        return response()->json([
            'message' => 'Cotización actualizada correctamente',
            'cotizacion' => $cotizacion->load(['items.proveedores', 'items.destinosEntrega']),
        ]);
    }

    public function delegar(Request $request, Cotizacion $cotizacion)
    {
        $this->ensureCanDelegateApproval($request);

        $request->validate([
            'delegado_id' => 'required_without:delegado_cotizacion_id|nullable|exists:users,id',
            'delegado_cotizacion_id' => 'required_without:delegado_id|nullable|exists:users,id',
        ]);

        $delegadoId = $request->integer('delegado_id') ?: $request->integer('delegado_cotizacion_id');

        $this->ensureSalesUser($delegadoId);

        $cotizacion->update([
            'delegado_id' => $delegadoId,
        ]);

        return response()->json([
            'message' => 'Aprobación de cotización delegada correctamente',
            'cotizacion' => $cotizacion->refresh()->load(['cliente', 'estadoCotizacion', 'user', 'delegado', 'delegadoCotizacion']),
        ]);
    }

    public function enviarRevision(Request $request, Cotizacion $cotizacion)
    {
        $request->validate([
            'comentario' => 'nullable|string|max:1000',
        ]);

        $this->ensureCanEditCotizacion($request, $cotizacion);

        $estadoAnterior = $cotizacion->estado_cotizacion_id;
        $estadoEnviadaId = $this->estadoCotizacionId('enviada');

        DB::transaction(function () use ($request, $cotizacion, $estadoAnterior, $estadoEnviadaId) {
            $cotizacion->update([
                'estado_cotizacion_id' => $estadoEnviadaId,
            ]);

            if ((int) $estadoAnterior !== (int) $estadoEnviadaId) {
                CotizacionHistorial::create([
                    'cotizacion_id' => $cotizacion->id,
                    'estado_anterior_id' => $estadoAnterior,
                    'estado_nuevo_id' => $estadoEnviadaId,
                    'comentario' => $request->input('comentario'),
                    'user_id' => $request->user()->id,
                ]);
            }
        });

        $cotizacion->refresh()->load(['cliente', 'estadoCotizacion', 'user', 'delegado', 'delegadoCotizacion']);
        $this->notifySuperadmins(new CotizacionEnviadaRevisionNotification($cotizacion, $request->user()));

        return response()->json([
            'message' => 'Cotización enviada a revisión correctamente',
            'cotizacion' => $cotizacion->refresh()->load(['cliente', 'estadoCotizacion', 'user', 'delegado', 'delegadoCotizacion']),
        ]);
    }

    public function cancelarRevision(Request $request, Cotizacion $cotizacion)
    {
        $this->ensureCanEditCotizacion($request, $cotizacion);

        if ((int) $cotizacion->estado_cotizacion_id !== (int) $this->estadoCotizacionId('enviada')) {
            abort(422, 'Solo se puede cancelar una cotizacion enviada a revision.');
        }

        $request->validate([
            'motivo' => 'nullable|string|max:1000',
        ]);

        $estadoAnterior = $cotizacion->estado_cotizacion_id;
        $estadoBorradorId = $this->estadoCotizacionId('borrador');

        DB::transaction(function () use ($request, $cotizacion, $estadoAnterior, $estadoBorradorId) {
            $cotizacion->update(['estado_cotizacion_id' => $estadoBorradorId]);

            CotizacionHistorial::create([
                'cotizacion_id' => $cotizacion->id,
                'estado_anterior_id' => $estadoAnterior,
                'estado_nuevo_id' => $estadoBorradorId,
                'comentario' => $request->input('motivo') ?: 'Envio a revision cancelado por el usuario.',
                'user_id' => $request->user()->id,
            ]);
        });

        return response()->json([
            'message' => 'El envio a revision fue cancelado y la cotizacion volvio a borrador.',
            'cotizacion' => $cotizacion->refresh()->load(['cliente', 'estadoCotizacion', 'user', 'delegado', 'delegadoCotizacion']),
        ]);
    }

    // Elimina el registro seleccionado de cotizaciones.
    public function destroy(Request $request, Cotizacion $cotizacion)
    {
        $this->ensureCanEditCotizacion($request, $cotizacion);

        $cotizacion->load(['items.proveedores', 'items.destinosEntrega']);

        $imagePaths = $cotizacion->items
            ->pluck('imagen')
            ->filter()
            ->map(fn (string $path): ?string => $this->normalizePublicStoragePath($path))
            ->filter()
            ->values();

        DB::transaction(function () use ($cotizacion) {
            $cotizacion->delete();
        });

        $imagePaths->each(fn (string $path) => Storage::disk('public')->delete($path));

        return response()->json([
            'message' => 'Cotización eliminada correctamente',
        ]);
    }

    public function duplicar(Request $request, Cotizacion $cotizacion)
    {
        $request->validate([
            'oportunidad_id' => 'required|integer|exists:licitaciones,id',
        ]);

        $oportunidad = Licitacion::findOrFail($request->integer('oportunidad_id'));
        $assignedUserId = (int) ($oportunidad->asignado_a ?: $oportunidad->ejecutivo_id);

        if ($assignedUserId > 0 && $assignedUserId !== (int) $request->user()->id) {
            abort(403, 'Solo el ejecutivo asignado puede duplicar una cotización para esta oportunidad.');
        }

        if ($oportunidad->tipo !== 'privado' && $oportunidad->cotizaciones()->exists()) {
            return response()->json([
                'message' => 'Esta oportunidad ya tiene una cotización vinculada.',
            ], 422);
        }

        $cotizacion->load([
            'items.proveedores',
            'items.destinosEntrega',
            'costosAdicionales',
        ]);

        $duplicada = DB::transaction(function () use ($request, $cotizacion, $oportunidad): Cotizacion {
            $estadoBorradorId = $this->estadoCotizacionId('borrador');
            $numeroOrigen = (string) $cotizacion->numero;
            $numero = $this->service->generarNumero();

            $datos = $cotizacion->getAttributes();
            unset($datos['id'], $datos['numero'], $datos['fecha'], $datos['estado_cotizacion_id'], $datos['delegado_id'], $datos['delegado_cotizacion_id'], $datos['user_id'], $datos['created_at'], $datos['updated_at']);

            $datos['numero'] = $numero;
            $datos['fecha'] = $this->todayBusinessDate();
            $datos['estado_cotizacion_id'] = $estadoBorradorId;
            $datos['user_id'] = $request->user()->id;
            $datos['delegado_id'] = null;
            $datos['delegado_cotizacion_id'] = null;
            $datos['subtotal'] = 0;
            $datos['igv'] = 0;
            $datos['total'] = 0;
            $datos['ganancia'] = 0;
            $datos['total_gasto'] = 0;

            $duplicada = Cotizacion::create($datos);

            $estadoItemPendienteId = EstadoCotizacionItem::query()
                ->where('nombre', 'like', '%pendiente%')
                ->value('id') ?? 1;

            foreach ($cotizacion->items as $item) {
                $itemDatos = $item->getAttributes();
                unset($itemDatos['id'], $itemDatos['cotizacion_id'], $itemDatos['created_at'], $itemDatos['updated_at']);
                $itemDatos['cotizacion_id'] = $duplicada->id;
                $itemDatos['estado_cotizacion_item_id'] = $estadoItemPendienteId;
                $nuevoItem = CotizacionItem::create($itemDatos);

                foreach ($item->proveedores as $proveedor) {
                    $proveedorDatos = $proveedor->getAttributes();
                    unset($proveedorDatos['id'], $proveedorDatos['cotizacion_item_id'], $proveedorDatos['created_at'], $proveedorDatos['updated_at']);
                    $proveedorDatos['cotizacion_item_id'] = $nuevoItem->id;
                    CotizacionItemProveedor::create($proveedorDatos);
                }

                foreach ($item->destinosEntrega as $destino) {
                    $destinoDatos = $destino->getAttributes();
                    unset($destinoDatos['id'], $destinoDatos['cotizacion_item_id'], $destinoDatos['created_at'], $destinoDatos['updated_at']);
                    $destinoDatos['cotizacion_item_id'] = $nuevoItem->id;
                    CotizacionItemDestino::create($destinoDatos);
                }
            }

            foreach ($cotizacion->costosAdicionales as $costo) {
                $costoDatos = $costo->getAttributes();
                unset($costoDatos['id'], $costoDatos['cotizacion_id'], $costoDatos['created_at'], $costoDatos['updated_at']);
                $costoDatos['cotizacion_id'] = $duplicada->id;
                CotizacionCostosAdicional::create($costoDatos);
            }

            $this->service->recalcular($duplicada);

            CotizacionHistorial::create([
                'cotizacion_id' => $duplicada->id,
                'estado_anterior_id' => null,
                'estado_nuevo_id' => $estadoBorradorId,
                'comentario' => "Cotización creada a partir de la cotización {$numeroOrigen}.",
                'user_id' => $request->user()->id,
            ]);

            CotizacionHistorial::create([
                'cotizacion_id' => $cotizacion->id,
                'estado_anterior_id' => $cotizacion->estado_cotizacion_id,
                'estado_nuevo_id' => $cotizacion->estado_cotizacion_id,
                'comentario' => "Cotización duplicada por {$request->user()->nombres} {$request->user()->apellidos}: {$numero}.",
                'user_id' => $request->user()->id,
            ]);

            $duplicada->load(['estadoCotizacion', 'moneda']);
            $oportunidad->cotizaciones()->create([
                'cotizacion_id' => $duplicada->id,
                'numero' => $duplicada->numero,
                'estado' => $duplicada->estadoCotizacion?->nombre ?? 'borrador',
                'monto' => $duplicada->total,
                'moneda' => $duplicada->moneda?->codigo,
                'origen' => 'generada',
                'creado_por_id' => $request->user()->id,
                'creado_por' => trim($request->user()->nombres.' '.$request->user()->apellidos),
                'creado_en' => now('America/Lima'),
            ]);

            $oportunidad->update([
                'estado' => 'cotizacion_generada',
                'modificado_por' => trim($request->user()->nombres.' '.$request->user()->apellidos),
                'modificado_en' => now('America/Lima'),
            ]);

            $oportunidad->historial()->create([
                'usuario' => trim($request->user()->nombres.' '.$request->user()->apellidos),
                'tipo' => 'cotizacion',
                'descripcion' => "Cotización {$duplicada->numero} duplicada y vinculada a la oportunidad.",
                'fecha' => now('America/Lima'),
            ]);

            return $duplicada->refresh();
        });

        return response()->json([
            'message' => "Cotización {$cotizacion->numero} duplicada correctamente.",
            'cotizacion' => $duplicada->load([
                'items.productoExterno',
                'items.proveedores',
                'items.destinosEntrega',
                'costosAdicionales',
                'cliente',
                'plantilla',
                'moneda',
                'estadoCotizacion',
            ]),
        ], 201);
    }

    // =========================
    // ITEMS
    // =========================

    public function addItem(Request $request, int $cotizacionId)
    {
        $request->validate([
            'descripcion' => 'required|string',
            'cantidad' => 'required|numeric|min:1',
            'aplica_costos_adicionales' => 'sometimes|boolean',
            'destino_entrega' => 'nullable|string|max:150',
            'destinos_entrega' => 'nullable|array',
            'destinos_entrega.*.destino_entrega' => 'required|string|max:150',
            'destinos_entrega.*.detalle_variante' => 'nullable|string|max:255',
            'destinos_entrega.*.cantidad' => 'required|integer|min:1',
            'destinos_entrega.*.margen' => 'nullable|numeric|min:0|max:99.99',
            'costo_base' => 'required|numeric|min:0',
            'margen' => 'required|numeric|min:0',
            'nota' => 'nullable|string',
            'modelo' => 'nullable|string|max:255',
            'garantia_meses' => 'nullable|integer|min:0|max:255',
            'disponibilidad_tipo' => 'required|in:stock,importacion',
            'disponibilidad_dias' => 'required|integer|min:1|max:200',
            'producto_id' => 'nullable|exists:productos,id',
            'producto_externo_id' => 'nullable|exists:productos_externos,id',
            'proveedor' => 'nullable|string',
            'link_proveedor' => 'nullable|string',
            'tipo' => 'nullable|string|in:catalogo,personalizado,externo',
            'proveedores' => 'nullable|array',
            'proveedores.*.proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'proveedores.*.nombre' => 'required|string|max:255',
            'proveedores.*.link' => 'nullable|string',
            'proveedores.*.precio' => 'nullable|numeric|min:0',
            'proveedores.*.notas' => 'nullable|string',
            'importacion_calculo' => 'nullable|array',
            'imagen' => 'sometimes|nullable|image|max:2048',
            'imagen_path' => 'sometimes|nullable|string|max:2048',
        ]);
        $this->ensureItemDestinosCantidades([[
            'cantidad' => $request->input('cantidad'),
            'destinos_entrega' => $request->input('destinos_entrega', []),
        ]]);

        $cotizacion = Cotizacion::findOrFail($cotizacionId);
        $this->ensureCanEditCotizacion($request, $cotizacion);

        DB::transaction(function () use ($request, $cotizacion, $cotizacionId) {

            $ultimoOrden = CotizacionItem::where('cotizacion_id', $cotizacionId)->max('orden') ?? 0;

            // Calcular valores iniciales para no violar NOT NULL
            $costoBase = (float) $request->costo_base;
            $margen = (float) $request->margen;
            $cantidad = (int) $request->cantidad;
            $valoresIniciales = $this->calcularValoresInicialesItem(
                $costoBase,
                $margen,
                $cantidad,
                $request->has('garantia_meses') ? $request->integer('garantia_meses') : null,
                $this->esPlantillaAlquilerId((int) $cotizacion->plantilla_id)
            );

            $itemData = [
                'cotizacion_id' => $cotizacionId,
                'descripcion' => $request->descripcion,
                'cantidad' => $cantidad,
                'aplica_costos_adicionales' => $request->boolean('aplica_costos_adicionales', true),
                'destino_entrega' => $cotizacion->entrega_multidestino ? $request->input('destino_entrega') : null,
                'costo_base' => $costoBase,
                'margen' => $margen,
                'nota' => $request->nota,
                'marca' => $request->marca,
                'modelo' => $request->modelo,
                'codigo' => $request->codigo,
                'unidad_medida' => $request->unidad_medida ?? 'UND',
                'garantia_meses' => $request->garantia_meses,
                'disponibilidad_tipo' => $request->disponibilidad_tipo,
                'disponibilidad_dias' => $request->disponibilidad_dias,
                'proveedor' => $this->primerProveedorNombre($request->input('proveedores'), $request->proveedor),
                'link_proveedor' => $this->primerProveedorLink($request->input('proveedores'), $request->link_proveedor),
                'orden' => $ultimoOrden + 1,
                'producto_id' => $request->producto_id ?? null,
                'producto_externo_id' => null,
                'tipo' => $request->tipo ?? ($request->producto_id ? 'catalogo' : 'personalizado'),
                'moneda_id' => $cotizacion->moneda_id,
                'plantilla_origen_id' => $cotizacion->plantilla_id,
                'precio_incluye_igv' => $this->plantillaIncluyeIgv($cotizacion->plantilla_id),

                // Valores calculados iniciales - recalcular() los refinará
                'costo_unitario' => $costoBase,
                'precio_venta' => $valoresIniciales['precio_venta'],
                'subtotal' => $valoresIniciales['subtotal'],
                'costo_total' => $valoresIniciales['costo_total'],
                'ganancia' => $valoresIniciales['ganancia'],
                'stock' => $request->stock ?? 0,
                'importacion_calculo' => $request->input('importacion_calculo'),
            ];

            if ($request->hasFile('imagen')) {
                $itemData['imagen'] = $request->file('imagen')->store('cotizacion-items', 'public');
            } elseif ($request->filled('imagen_path')) {
                $itemData['imagen'] = $this->normalizePublicStoragePath($request->string('imagen_path')->toString());
            } elseif ($request->filled('producto_id')) {
                $itemData['imagen'] = Producto::whereKey($request->integer('producto_id'))->value('imagen');
            }

            $itemData['producto_externo_id'] = $this->resolveProductoExternoId($itemData);

            $item = CotizacionItem::create($itemData);
            $this->syncItemProveedores($item, $request->input('proveedores'));
            $this->syncItemDestinos($item, $request->input('destinos_entrega'));

            $cotizacion = Cotizacion::findOrFail($cotizacionId);

            $this->service->recalcular($cotizacion);
        });

        return response()->json(['message' => 'Item agregado']);
    }

    public function updateItem(Request $request, int $id)
    {
        $item = CotizacionItem::findOrFail($id);
        $this->ensureCanEditCotizacion($request, $item->cotizacion);

        $request->validate([
            'descripcion' => 'nullable|string',
            'cantidad' => 'nullable|numeric|min:1',
            'aplica_costos_adicionales' => 'sometimes|boolean',
            'destino_entrega' => 'nullable|string|max:150',
            'destinos_entrega' => 'nullable|array',
            'destinos_entrega.*.destino_entrega' => 'required|string|max:150',
            'destinos_entrega.*.detalle_variante' => 'nullable|string|max:255',
            'destinos_entrega.*.cantidad' => 'required|integer|min:1',
            'destinos_entrega.*.margen' => 'nullable|numeric|min:0|max:99.99',
            'costo_base' => 'nullable|numeric|min:0',
            'margen' => 'nullable|numeric|min:0',
            'nota' => 'nullable|string',
            'stock' => 'nullable|integer|min:0',
            'garantia_meses' => 'nullable|integer|min:0|max:255',
            'disponibilidad_tipo' => 'nullable|in:stock,importacion',
            'disponibilidad_dias' => 'nullable|integer|min:1|max:200',
            'producto_id' => 'nullable|exists:productos,id',
            'producto_externo_id' => 'nullable|exists:productos_externos,id',
            'proveedor' => 'nullable|string',
            'link_proveedor' => 'nullable|string',
            'tipo' => 'nullable|string|in:catalogo,personalizado,externo',
            'proveedores' => 'nullable|array',
            'proveedores.*.proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'proveedores.*.nombre' => 'required|string|max:255',
            'proveedores.*.link' => 'nullable|string',
            'proveedores.*.precio' => 'nullable|numeric|min:0',
            'proveedores.*.notas' => 'nullable|string',
            'importacion_calculo' => 'nullable|array',
            'imagen' => 'sometimes|nullable|image|max:2048',
        ]);
        $this->ensureItemDestinosCantidades([[
            'cantidad' => $request->input('cantidad', $item->cantidad),
            'destinos_entrega' => $request->input('destinos_entrega', []),
        ]]);

        DB::transaction(function () use ($request, $item) {

            $costoBase = (float) ($request->costo_base ?? $item->costo_base);
            $margen = (float) ($request->margen ?? $item->margen);
            $cantidad = (int) ($request->cantidad ?? $item->cantidad);
            $valoresIniciales = $this->calcularValoresInicialesItem(
                $costoBase,
                $margen,
                $cantidad,
                $request->has('garantia_meses')
                    ? $request->integer('garantia_meses')
                    : (int) ($item->garantia_meses ?? 0),
                $this->esPlantillaAlquilerId((int) $item->cotizacion->plantilla_id)
            );

            $itemData = [
                ...$request->only([
                    'descripcion',
                    'cantidad',
                    'aplica_costos_adicionales',
                    'destino_entrega',
                    'costo_base',
                    'margen',
                    'nota',
                    'marca',
                    'codigo',
                    'unidad_medida',
                    'garantia_meses',
                    'disponibilidad_tipo',
                    'disponibilidad_dias',
                    'proveedor',
                    'link_proveedor',
                    'producto_id',
                    'producto_externo_id',
                    'stock',
                    'tipo',
                    'importacion_calculo',
                ]),
                'costo_unitario' => $costoBase,
                'precio_venta' => $valoresIniciales['precio_venta'],
                'subtotal' => $valoresIniciales['subtotal'],
                'costo_total' => $valoresIniciales['costo_total'],
                'ganancia' => $valoresIniciales['ganancia'],
                'tipo' => $request->tipo ?? $item->tipo,
            ];

            if ($request->hasFile('imagen')) {
                $itemData['imagen'] = $request->file('imagen')->store('cotizacion-items', 'public');
            } elseif ($request->filled('imagen_path')) {
                $itemData['imagen'] = $this->normalizePublicStoragePath($request->string('imagen_path')->toString());
            }

            if ($request->has('proveedores')) {
                $itemData['proveedor'] = $this->primerProveedorNombre($request->input('proveedores'), $itemData['proveedor'] ?? null);
                $itemData['link_proveedor'] = $this->primerProveedorLink($request->input('proveedores'), $itemData['link_proveedor'] ?? null);
            }

            $snapshotForProductoExterno = [
                ...$item->toArray(),
                ...$itemData,
                'moneda_id' => $item->cotizacion->moneda_id,
                'plantilla_origen_id' => $item->cotizacion->plantilla_id,
                'precio_incluye_igv' => $this->plantillaIncluyeIgv($item->cotizacion->plantilla_id),
            ];
            $itemData['producto_externo_id'] = $this->resolveProductoExternoId($snapshotForProductoExterno);

            $item->update($itemData);
            $this->syncItemProveedores($item, $request->input('proveedores'));
            if ($request->has('destinos_entrega')) {
                $this->syncItemDestinos($item, $request->input('destinos_entrega'));
            }

            $this->service->recalcular($item->cotizacion);
        });

        return response()->json(['message' => 'Item actualizado']);
    }

    public function reorderItems(Request $request, int $id)
    {
        $request->validate([
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'required|integer|distinct|exists:cotizacion_items,id',
        ]);

        $cotizacion = Cotizacion::findOrFail($id);
        $this->ensureCanEditCotizacion($request, $cotizacion);

        $itemIds = collect($request->input('item_ids'))
            ->map(fn ($itemId): int => (int) $itemId)
            ->values();

        $existingIds = $cotizacion->items()
            ->whereIn('id', $itemIds)
            ->pluck('id')
            ->map(fn ($itemId): int => (int) $itemId)
            ->sort()
            ->values();

        $expectedIds = $cotizacion->items()
            ->pluck('id')
            ->map(fn ($itemId): int => (int) $itemId)
            ->sort()
            ->values();

        if ($existingIds->count() !== $itemIds->count() || $existingIds->all() !== $expectedIds->all()) {
            return response()->json([
                'message' => 'El orden debe incluir todos los items de la cotizacion.',
                'errors' => [
                    'item_ids' => ['El orden enviado no coincide con los items de la cotizacion.'],
                ],
            ], 422);
        }

        DB::transaction(function () use ($itemIds): void {
            foreach ($itemIds as $index => $itemId) {
                CotizacionItem::whereKey($itemId)->update([
                    'orden' => $index + 1,
                ]);
            }
        });

        return response()->json([
            'message' => 'Orden de items actualizado',
            'items' => $cotizacion->refresh()->items()->with(['producto', 'productoExterno', 'proveedores'])->get(),
        ]);
    }

    public function deleteItem(Request $request, int $id)
    {
        $item = CotizacionItem::findOrFail($id);
        $this->ensureCanEditCotizacion($request, $item->cotizacion);

        DB::transaction(function () use ($item) {

            $cotizacion = $item->cotizacion;

            $item->delete();

            $this->service->recalcular($cotizacion);
        });

        return response()->json(['message' => 'Item eliminado correctamente']);
    }

    public function desactivarItem(int $id)
    {
        $item = CotizacionItem::findOrFail($id);

        $item->update(['activo' => false]);

        return response()->json(['message' => 'Item desactivado']);
    }

    public function activarItem(int $id)
    {
        $item = CotizacionItem::findOrFail($id);

        $item->update(['activo' => true]);

        return response()->json(['message' => 'Item activado']);
    }

    public function indexItems(Request $request)
    {
        $query = CotizacionItem::with('proveedores');
        if ($request->has('cotizacion_id')) {
            $query->where('cotizacion_id', $request->cotizacion_id);
        }

        return response()->json($query->latest()->paginate(10));
    }

    public function allItems(Request $request)
    {
        $request->validate([
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = CotizacionItem::with('proveedores');

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();

            $query->where(function ($query) use ($search): void {
                $query->where('descripcion', 'like', "%{$search}%")
                    ->orWhere('marca', 'like', "%{$search}%")
                    ->orWhere('modelo', 'like', "%{$search}%")
                    ->orWhere('codigo', 'like', "%{$search}%")
                    ->orWhere('proveedor', 'like', "%{$search}%")
                    ->orWhereHas('proveedores', function ($query) use ($search): void {
                        $query->where('nombre', 'like', "%{$search}%")
                            ->orWhere('link', 'like', "%{$search}%");
                    });
            });
        }

        return response()->json($query->latest()->paginate($request->integer('per_page', 10)));
    }

    // =========================
    // COSTOS ADICIONALES
    // =========================

    public function addCosto(Request $request, int $cotizacionId)
    {
        $request->validate([
            'tipo' => 'required|string',
            'descripcion' => 'nullable|string',
            'monto' => 'required|numeric|min:0',
            'imagen_evidencia' => 'nullable|string|max:7000000',
            'destino_entrega' => 'nullable|string|max:150',
        ]);

        $cotizacion = Cotizacion::findOrFail($cotizacionId);
        $this->ensureCanEditCotizacion($request, $cotizacion);

        DB::transaction(function () use ($request, $cotizacionId) {

            CotizacionCostosAdicional::create([
                'cotizacion_id' => $cotizacionId,
                'tipo' => $request->tipo,
                'monto' => $request->monto,
                'descripcion' => $request->input('descripcion'),
                'imagen_evidencia' => $request->input('imagen_evidencia'),
                'destino_entrega' => Cotizacion::findOrFail($cotizacionId)->entrega_multidestino ? $request->input('destino_entrega') : null,
            ]);

            $cotizacion = Cotizacion::findOrFail($cotizacionId);

            $this->service->recalcular($cotizacion);
        });

        return response()->json(['message' => 'Costo agregado']);
    }

    public function deleteCosto(Request $request, int $id)
    {
        $costo = CotizacionCostosAdicional::findOrFail($id);
        $this->ensureCanEditCotizacion($request, $costo->cotizacion);

        DB::transaction(function () use ($costo) {

            $cotizacion = $costo->cotizacion;

            $costo->delete();

            $this->service->recalcular($cotizacion);
        });

        return response()->json(['message' => 'Costo eliminado']);
    }

    // =========================
    // ACCIONES
    // =========================

    public function recalcular(Request $request, int $id)
    {
        $cotizacion = Cotizacion::findOrFail($id);
        $this->ensureCanEditCotizacion($request, $cotizacion);

        $this->service->recalcular($cotizacion);

        return response()->json([
            'message' => 'Recalculado correctamente',
        ]);
    }

    public function historial(Request $request, int $id)
    {
        $cotizacion = Cotizacion::findOrFail($id);

        $historial = CotizacionHistorial::where('cotizacion_id', $id)
            ->with([
                'estadoAnterior',
                'estadoNuevo',
                'usuario:id,nombres,apellidos,email',
            ])
            ->latest()
            ->paginate($request->per_page ?? 15);

        return response()->json($historial);
    }

    // =========================
    // EXPORTACION PDF
    // =========================
    public function versiones(Request $request, Cotizacion $cotizacion)
    {
        $versiones = $cotizacion->versiones()
            ->with(['creador:id,nombres,apellidos,email', 'aprobador:id,nombres,apellidos,email'])
            ->get();
        $modificaciones = $cotizacion->modificaciones()
            ->with(['solicitante:id,nombres,apellidos,email', 'revisor:id,nombres,apellidos,email'])
            ->latest()
            ->get();

        if ($this->shouldHideProfitability($request)) {
            $versiones->each(function ($version): void {
                $snapshot = is_array($version->snapshot) ? $version->snapshot : [];
                $version->snapshot = $this->hidePayloadProfitability($snapshot);
            });

            $modificaciones->each(function ($modificacion): void {
                $propuesta = is_array($modificacion->propuesta) ? $modificacion->propuesta : [];
                $modificacion->propuesta = $this->hidePayloadProfitability($propuesta);
            });
        }

        return response()->json([
            'cotizacion_id' => $cotizacion->id,
            'numero' => $cotizacion->numero,
            'version_vigente' => $cotizacion->versiones()->max('version_number') ?: 1,
            'versiones' => $versiones,
            'modificaciones' => $modificaciones,
        ]);
    }

    public function solicitarModificacion(Request $request, Cotizacion $cotizacion)
    {
        $this->ensureCanRequestModification($request, $cotizacion);
        $this->ensureCotizacionIsApproved($cotizacion);

        $request->validate([
            'motivo' => 'required|string|max:1000',
            'version_id' => 'required|integer|exists:cotizacion_versiones,id',
        ]);

        $modificacion = null;

        DB::transaction(function () use ($request, $cotizacion, &$modificacion) {
            $versionOriginal = $this->ensureCotizacionVersionSnapshot(
                $cotizacion,
                $request->user()->id,
                'Version original antes de solicitud de modificacion.'
            );
            $versionSeleccionada = $cotizacion->versiones()
                ->whereKey($request->integer('version_id'))
                ->first();

            if (! $versionSeleccionada) {
                abort(422, 'La version seleccionada no pertenece a esta cotizacion.');
            }

            $versionVigente = $this->latestCotizacionVersion($cotizacion) ?? $versionOriginal;

            $pendiente = $cotizacion->modificaciones()
                ->whereIn('estado', [
                    CotizacionModificacion::ESTADO_BORRADOR,
                    CotizacionModificacion::ESTADO_EN_REVISION,
                ])
                ->lockForUpdate()
                ->first();

            if ($pendiente) {
                abort(422, 'Ya existe una modificacion pendiente para esta cotizacion.');
            }

            $modificacion = CotizacionModificacion::create([
                'cotizacion_id' => $cotizacion->id,
                'original_version_id' => $versionVigente->id,
                'version_number' => $versionVigente->version_number + 1,
                'estado' => CotizacionModificacion::ESTADO_BORRADOR,
                'motivo' => $request->string('motivo')->toString(),
                'propuesta' => $this->buildCotizacionEditablePayloadFromSnapshot($versionSeleccionada->snapshot),
                'requested_by' => $request->user()->id,
            ]);

            CotizacionHistorial::create([
                'cotizacion_id' => $cotizacion->id,
                'estado_anterior_id' => $cotizacion->estado_cotizacion_id,
                'estado_nuevo_id' => $cotizacion->estado_cotizacion_id,
                'comentario' => sprintf(
                    'Modificacion V%s creada: %s',
                    $modificacion->version_number,
                    $modificacion->motivo
                ),
                'user_id' => $request->user()->id,
            ]);
        });

        if ($modificacion) {
            $modificacion->load('cotizacion');
            $this->notifySuperadmins(new CotizacionModificacionSolicitadaNotification($modificacion, $request->user()));
        }

        return response()->json([
            'message' => 'Solicitud de modificacion creada correctamente',
            'modificacion' => $modificacion?->load(['cotizacion', 'originalVersion', 'solicitante']),
        ], 201);
    }

    public function showModificacion(Request $request, CotizacionModificacion $modificacion)
    {
        $this->ensureCanViewModification($request, $modificacion);

        return response()->json(
            $modificacion->load([
                'cotizacion.estadoCotizacion',
                'originalVersion',
                'solicitante:id,nombres,apellidos,email',
                'revisor:id,nombres,apellidos,email',
            ])
        );
    }

    public function updateModificacion(Request $request, CotizacionModificacion $modificacion)
    {
        $this->ensureCanEditModification($request, $modificacion);

        $request->validate([
            'comentario_reenvio_revision' => 'nullable|string|max:1000',
        ]);

        $payload = $this->buildCotizacionProposalPayload($request, $modificacion->cotizacion);

        $isAlreadyInReview = $modificacion->estado === CotizacionModificacion::ESTADO_EN_REVISION;

        $modificacion->update([
            'estado' => $isAlreadyInReview ? CotizacionModificacion::ESTADO_EN_REVISION : CotizacionModificacion::ESTADO_BORRADOR,
            'propuesta' => $payload,
            'comentario_reenvio_revision' => $isAlreadyInReview ? $modificacion->comentario_reenvio_revision : null,
            'submitted_at' => $isAlreadyInReview ? ($modificacion->submitted_at ?? now()) : null,
        ]);

        return response()->json([
            'message' => $isAlreadyInReview ? 'Modificacion en revision actualizada' : 'Modificacion guardada como borrador',
            'modificacion' => $modificacion->refresh()->load(['cotizacion', 'solicitante']),
        ]);
    }

    public function enviarModificacionRevision(Request $request, CotizacionModificacion $modificacion)
    {
        $this->ensureCanEditModification($request, $modificacion);

        $request->validate([
            'comentario_reenvio_revision' => 'nullable|string|max:1000',
        ]);

        $modificacion->loadMissing('cotizacion');

        if (! $this->modificacionTocaMontos($modificacion->cotizacion, $modificacion->propuesta ?? [])) {
            $version = null;

            DB::transaction(function () use ($request, $modificacion, &$version) {
                $version = $this->aprobarModificacionInternamente(
                    $request,
                    $modificacion,
                    'Aprobacion automatica: la modificacion no altera montos.'
                );
            });

            $modificacion->refresh()->load(['cotizacion', 'solicitante']);

            if ($modificacion->solicitante) {
                $modificacion->solicitante->notify(new CotizacionModificacionAprobadaNotification($modificacion, $request->user()));
            }

            //Informar a los superadministradores de la autoaprobacion
            $this->notifySuperadmins(new CotizacionModificacionAutoaprobadaNotification($modificacion, $modificacion->solicitante ?? $request->user()));

            $this->notifyLicitacionUsersIfLinked($modificacion->cotizacion->refresh()->load('estadoCotizacion'));

            return response()->json([
                'message' => 'Modificacion aprobada automaticamente porque no altera montos',
                'version' => $version,
                'modificacion' => $modificacion->refresh()->load(['cotizacion', 'solicitante']),
                'cotizacion' => $modificacion->cotizacion->refresh()->load([
                    'items.proveedores',
                    'items.destinosEntrega',
                    'costosAdicionales',
                    'cliente',
                    'estadoCotizacion',
                    'user',
                    'delegado',
                    'delegadoCotizacion',
                ]),
            ]);
        }

        $modificacion->update([
            'estado' => CotizacionModificacion::ESTADO_EN_REVISION,
            'comentario_reenvio_revision' => $request->filled('comentario_reenvio_revision')
                ? $request->string('comentario_reenvio_revision')->toString()
                : null,
            'submitted_at' => now(),
        ]);

        $modificacion->refresh()->load('cotizacion');
        $this->notifySuperadmins(new CotizacionModificacionEnRevisionNotification($modificacion, $request->user()));

        return response()->json([
            'message' => 'Modificacion enviada a revision',
            'modificacion' => $modificacion->refresh()->load(['cotizacion', 'solicitante']),
        ]);
    }

    public function aprobarModificacion(Request $request, CotizacionModificacion $modificacion)
    {
        $this->ensureCanReviewModification($request);

        if ($modificacion->estado !== CotizacionModificacion::ESTADO_EN_REVISION) {
            abort(422, 'Solo se pueden aprobar modificaciones en revision.');
        }

        $version = null;

        DB::transaction(function () use ($request, $modificacion, &$version) {
            $version = $this->aprobarModificacionInternamente(
                $request,
                $modificacion,
                $request->input('comentario_revision')
            );
        });

        $modificacion->refresh()->load(['cotizacion', 'solicitante']);

        if ($modificacion->solicitante) {
            $modificacion->solicitante->notify(new CotizacionModificacionAprobadaNotification($modificacion, $request->user()));
        }

        $this->notifyLicitacionUsersIfLinked($modificacion->cotizacion->refresh()->load('estadoCotizacion'));

        return response()->json([
            'message' => 'Modificacion aprobada y aplicada como nueva version vigente',
            'version' => $version,
            'cotizacion' => $modificacion->cotizacion->refresh()->load([
                'items.proveedores',
                'items.destinosEntrega',
                'costosAdicionales',
                'cliente',
                'estadoCotizacion',
                'user',
                'delegado',
                'delegadoCotizacion',
            ]),
        ]);
    }

    public function cancelarModificacion(Request $request, CotizacionModificacion $modificacion)
    {
        $this->ensureCanEditModification($request, $modificacion);

        if (! in_array($modificacion->estado, [
            CotizacionModificacion::ESTADO_BORRADOR,
            CotizacionModificacion::ESTADO_EN_REVISION,
        ], true)) {
            abort(422, 'Solo se puede cancelar una modificacion pendiente.');
        }

        $request->validate([
            'motivo' => 'nullable|string|max:1000',
        ]);

        $motivoCancelacion = $request->input('motivo') ?: 'Modificacion cancelada por el usuario.';

        $modificacion->update([
            'estado' => CotizacionModificacion::ESTADO_CANCELADA,
            'comentario_revision' => $motivoCancelacion,
            'submitted_at' => null,
        ]);

        $modificacion->loadMissing('cotizacion');
        CotizacionHistorial::create([
            'cotizacion_id' => $modificacion->cotizacion_id,
            'estado_anterior_id' => $modificacion->cotizacion?->estado_cotizacion_id,
            'estado_nuevo_id' => $modificacion->cotizacion?->estado_cotizacion_id,
            'comentario' => sprintf('Modificacion V%s cancelada: %s', $modificacion->version_number, $motivoCancelacion),
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'message' => 'La modificacion fue cancelada; la version vigente permanece intacta.',
            'modificacion' => $modificacion->refresh()->load(['cotizacion', 'solicitante']),
        ]);
    }

    public function rechazarModificacion(Request $request, CotizacionModificacion $modificacion)
    {
        $this->ensureCanReviewModification($request);

        if ($modificacion->estado !== CotizacionModificacion::ESTADO_EN_REVISION) {
            abort(422, 'Solo se pueden rechazar modificaciones en revision.');
        }

        $request->validate([
            'comentario_revision' => 'required|string|max:1000',
        ]);

        $comentarioRechazo = $request->string('comentario_revision')->toString();

        $modificacion->update([
            'estado' => CotizacionModificacion::ESTADO_RECHAZADA,
            'reviewed_by' => $request->user()->id,
            'comentario_revision' => $comentarioRechazo,
            'reviewed_at' => now(),
        ]);

        $modificacion->loadMissing('cotizacion');
        CotizacionHistorial::create([
            'cotizacion_id' => $modificacion->cotizacion_id,
            'estado_anterior_id' => $modificacion->cotizacion?->estado_cotizacion_id,
            'estado_nuevo_id' => $modificacion->cotizacion?->estado_cotizacion_id,
            'comentario' => sprintf('Modificacion V%s rechazada: %s', $modificacion->version_number, $comentarioRechazo),
            'user_id' => $request->user()->id,
        ]);

        $modificacion->refresh()->load(['cotizacion', 'solicitante', 'revisor']);

        if ($modificacion->solicitante) {
            $modificacion->solicitante->notify(new CotizacionModificacionRechazadaNotification(
                $modificacion,
                $request->user(),
                $request->string('comentario_revision')->toString()
            ));
        }

        return response()->json([
            'message' => 'Modificacion rechazada; se conserva la version aprobada vigente',
            'modificacion' => $modificacion,
        ]);
    }

    private function aprobarModificacionInternamente(
        Request $request,
        CotizacionModificacion $modificacion,
        ?string $comentarioRevision = null
    ): CotizacionVersion {
        $cotizacion = $modificacion->cotizacion()->lockForUpdate()->firstOrFail();
        $this->ensureCotizacionIsApproved($cotizacion);
        $this->ensureCotizacionVersionSnapshot(
            $cotizacion,
            $modificacion->requested_by,
            'Version original antes de aprobar modificacion.'
        );
        $nextVersionNumber = ($this->latestCotizacionVersion($cotizacion)?->version_number ?? 1) + 1;

        $this->applyCotizacionProposalPayload($request, $cotizacion, $modificacion->propuesta);

        $cotizacion->update([
            'estado_cotizacion_id' => $this->estadoCotizacionId('aprobada'),
        ]);

        $version = CotizacionVersion::create([
            'cotizacion_id' => $cotizacion->id,
            'version_number' => $nextVersionNumber,
            'numero_version' => $this->numeroVersion($cotizacion, $nextVersionNumber),
            'snapshot' => $this->buildCotizacionSnapshot($cotizacion->refresh()),
            'created_by' => $modificacion->requested_by,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'notas' => $modificacion->motivo,
        ]);

        $modificacion->update([
            'estado' => CotizacionModificacion::ESTADO_APROBADA,
            'version_number' => $nextVersionNumber,
            'reviewed_by' => $request->user()->id,
            'comentario_revision' => $comentarioRevision,
            'reviewed_at' => now(),
        ]);

        CotizacionHistorial::create([
            'cotizacion_id' => $cotizacion->id,
            'estado_anterior_id' => $cotizacion->estado_cotizacion_id,
            'estado_nuevo_id' => $cotizacion->estado_cotizacion_id,
            'comentario' => sprintf(
                'Modificacion V%s aprobada y aplicada como nueva version vigente.',
                $nextVersionNumber
            ),
            'user_id' => $request->user()->id,
        ]);

        return $version;
    }

    public function exportarPdf(Request $request, Cotizacion $cotizacion)
    {
        $cotizacion = Cotizacion::with([
            'cliente',
            'items.producto',
            'items.productoExterno',
            'items.proveedores',
            'items.destinosEntrega',
            'user.profile',
            'plantilla',
            'moneda',
            'estadoCotizacion',
        ])->findOrFail($cotizacion->id);

        $user = $request->user();
        $soloPdfDesdeOportunidad = $user?->can('licitaciones.cotizaciones_pdf')
            || ($user?->can('licitaciones') && ! $user?->can('cotizaciones.exportar'));

        if ($request->boolean('desde_oportunidad') || $soloPdfDesdeOportunidad) {
            $this->ensureCanExportPdfFromOpportunity($cotizacion);
        }

        // Validar plantilla:
        if (! $cotizacion->plantilla || ! $cotizacion->plantilla->activo) {
            abort(404, 'Plantilla no disponible');
        }

        $vista = $this->resolveCotizacionPdfView((string) $cotizacion->plantilla->formato_pdf);
        $empresaConfiguracion = EmpresaConfiguracion::current();

        // Generar PDF usando la vista dinámica
        $pdf = Pdf::loadView($vista, compact('cotizacion', 'empresaConfiguracion'))
            ->setPaper('A4', 'portrait')
            ->setOptions([
                'isRemoteEnabled' => false,
                'isLocalEnabled' => true,  // <- agrega esto
                'chroot' => public_path(), // <- restringe acceso a public/

            ]); // Permitir cargar imágenes remotas

        // Vista previa en el navegador
        $filename = $this->buildCotizacionPdfFilename($cotizacion);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $this->buildUtf8AttachmentDisposition($filename),
            'X-Suggested-Filename' => $this->buildAsciiPdfFilenameFallback($filename),
        ]);
    }

    // Genera el PDF de una version especifica de la cotizacion.
    public function exportarVersionPdf(Request $request, Cotizacion $cotizacion, CotizacionVersion $version)
    {
        if ((int) $version->cotizacion_id !== (int) $cotizacion->id) {
            abort(404, 'La version no pertenece a esta cotizacion.');
        }

        $cotizacion = $this->cotizacionDesdeSnapshot($cotizacion, $version);
        $user = $request->user();
        $soloPdfDesdeOportunidad = $user?->can('licitaciones.cotizaciones_pdf')
            || ($user?->can('licitaciones') && ! $user?->can('cotizaciones.exportar'));

        if ($request->boolean('desde_oportunidad') || $soloPdfDesdeOportunidad) {
            $this->ensureCanExportPdfFromOpportunity($cotizacion);
        }

        if (! $cotizacion->plantilla || ! $cotizacion->plantilla->activo) {
            abort(404, 'Plantilla no disponible');
        }

        $vista = $this->resolveCotizacionPdfView((string) $cotizacion->plantilla->formato_pdf);
        $empresaConfiguracion = EmpresaConfiguracion::current();
        $pdf = Pdf::loadView($vista, compact('cotizacion', 'empresaConfiguracion'))
            ->setPaper('A4', 'portrait')
            ->setOptions([
                'isRemoteEnabled' => false,
                'isLocalEnabled' => true,
                'chroot' => public_path(),
            ]);

        $filename = $this->buildCotizacionPdfFilename($cotizacion, $version->numero_version);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $this->buildUtf8AttachmentDisposition($filename),
            'X-Suggested-Filename' => $this->buildAsciiPdfFilenameFallback($filename),
        ]);
    }

    private function cotizacionDesdeSnapshot(Cotizacion $cotizacion, CotizacionVersion $version): Cotizacion
    {
        $snapshot = is_array($version->snapshot) ? $version->snapshot : [];
        $header = is_array($snapshot['cotizacion'] ?? null) ? $snapshot['cotizacion'] : [];

        $cotizacion->forceFill(array_intersect_key($header, array_flip([
            'numero',
            'fecha',
            'validez_dias',
            'forma_pago',
            'adelanto',
            'adelanto_porcentaje',
            'cuota_mensual',
            'cuota_mensual_meses',
            'entrega_provincia',
            'entrega_destino',
            'entrega_multidestino',
            'tipo_cambio',
            'titulo',
            'modo_distribucion',
            'moneda_id',
            'subtotal',
            'igv',
            'total',
            'ganancia',
            'total_gasto',
            'cliente_id',
            'plantilla_id',
            'estado_cotizacion_id',
            'user_id',
            'plataforma_id',
            'cliente_nombre',
            'cliente_ruc',
            'cliente_contacto',
            'cliente_telefono',
            'cliente_correo',
            'delegado_id',
            'delegado_cotizacion_id',
        ])));

        $items = collect($snapshot['items'] ?? [])->map(function (array $item) use ($cotizacion): CotizacionItem {
            $itemAttributes = $item;
            unset($itemAttributes['proveedores'], $itemAttributes['destinos_entrega']);

            $itemModel = new CotizacionItem();
            $itemModel->forceFill($itemAttributes);
            $itemModel->setAttribute('cotizacion_id', $cotizacion->id);
            $itemModel->setRelation('proveedores', collect($item['proveedores'] ?? [])->map(function (array $provider): CotizacionItemProveedor {
                $providerModel = new CotizacionItemProveedor();
                $providerModel->forceFill($provider);
                return $providerModel;
            })->values());
            $itemModel->setRelation('destinosEntrega', collect($item['destinos_entrega'] ?? [])->map(function (array $destination): CotizacionItemDestino {
                $destinationModel = new CotizacionItemDestino();
                $destinationModel->forceFill($destination);
                return $destinationModel;
            })->values());

            return $itemModel;
        })->values();

        $costos = collect($snapshot['costos'] ?? [])->map(function (array $cost): CotizacionCostosAdicional {
            $costModel = new CotizacionCostosAdicional();
            $costModel->forceFill($cost);
            return $costModel;
        })->values();

        $cotizacion->setRelation('items', $items);
        $cotizacion->setRelation('costosAdicionales', $costos);
        $cotizacion->setRelation('cliente', Cliente::find($cotizacion->cliente_id) ?: $cotizacion->cliente);
        $cotizacion->setRelation('plantilla', Plantilla::find($cotizacion->plantilla_id) ?: $cotizacion->plantilla);
        $cotizacion->setRelation('moneda', Moneda::find($cotizacion->moneda_id) ?: $cotizacion->moneda);
        $cotizacion->setRelation('user', User::find($cotizacion->user_id) ?: $cotizacion->user);

        return $cotizacion;
    }

    private function ensureCanExportPdfFromOpportunity(Cotizacion $cotizacion): void
    {
        $estado = mb_strtolower((string) $cotizacion->estadoCotizacion?->nombre);

        if (! in_array($estado, ['aprobada', 'oc registrada', 'oc_registrada'], true)) {
            abort(422, 'La cotizacion vinculada solo puede descargarse desde la oportunidad cuando este aprobada o tenga una OC registrada.');
        }

        $hasPendingModification = $cotizacion->modificaciones()
            ->whereIn('estado', [
                CotizacionModificacion::ESTADO_BORRADOR,
                CotizacionModificacion::ESTADO_EN_REVISION,
            ])
            ->exists();

        if ($hasPendingModification) {
            abort(422, 'La cotizacion tiene una modificacion pendiente. El PDF se habilitara cuando sea aprobada.');
        }
    }

    // =========================
    // PLANTILLAS
    // =========================

    public function indexPlantillas(Request $request)
    {
        $query = Plantilla::query();

        if ($request->has('activo')) {
            $query->where('activo', $request->activo);
        }

        return response()->json($query->get());
    }

    // =========================
    // PLANTAFORMAS
    // =========================

    public function indexPlataformas(Request $request)
    {
        return Plataforma::all()->map(function ($plataforma) {
            return [
                'id' => $plataforma->id,
                'nombre' => ucfirst($plataforma->nombre),
            ];
        });
    }

    // =========================
    // ESTADO COTIZACION
    // =========================

    public function indexEstadoCotizacion(Request $request)
    {
        $query = EstadoCotizacion::query();

        return response()->json($query);
    }

    // =========================
    // ESTADO COTIZACION ITEM
    // =========================

    public function indexEstadoCotizacionItem(Request $request)
    {
        $query = EstadoCotizacionItem::query();

        return response()->json($query);
    }

    // =========================
    // MONEDA
    // =========================

    public function indexMonedas(Request $request)
    {
        $query = Moneda::query();

        return response()->json($query);
    }

    // =========================
    // COTIZACION COMPLETA
    // =========================
    public function storeCompleta(Request $request)
    {
        $request->validate([
            'oportunidad_id' => 'required|integer|exists:licitaciones,id',
            'cliente_id' => 'required|exists:clientes,id',
            'plantilla_id' => 'required|exists:plantillas,id',
            'plataforma_id' => 'required|exists:plataformas,id',
            'titulo' => 'required|string',
            'modo_distribucion' => 'nullable|in:POR_ITEM,POR_CANTIDAD',
            'moneda_id' => 'required|exists:monedas,id',
            'delegado_id' => 'nullable|exists:users,id',
            'delegado_cotizacion_id' => 'nullable|exists:users,id',
            'validez_dias' => 'nullable|integer|min:1|max:365',
            'estado_cotizacion_id' => 'nullable|exists:estado_cotizaciones,id',
            'forma_pago' => 'nullable|in:'.implode(',', self::FORMAS_PAGO),
            'adelanto' => 'sometimes|boolean',
            'adelanto_porcentaje' => 'nullable|numeric|min:0.01|max:99.99',
            'cuota_mensual' => 'sometimes|boolean',
            'cuota_mensual_meses' => 'nullable|integer|min:1|max:120',
            'entrega_provincia' => 'sometimes|boolean',
            'entrega_destino' => 'nullable|string|max:150',
            'entrega_multidestino' => 'sometimes|boolean',
            'cliente_contacto' => 'nullable|string|max:255',
            'comentario' => 'nullable|string|max:1000',

            'items' => 'required|array|min:1',

            'items.*.descripcion' => 'required|string',
            'items.*.cantidad' => 'required|numeric|min:1',
            'items.*.aplica_costos_adicionales' => 'sometimes|boolean',
            'items.*.destino_entrega' => 'nullable|string|max:150',
            'items.*.destinos_entrega' => 'nullable|array',
            'items.*.destinos_entrega.*.destino_entrega' => 'required|string|max:150',
            'items.*.destinos_entrega.*.detalle_variante' => 'nullable|string|max:255',
            'items.*.destinos_entrega.*.cantidad' => 'required|integer|min:1',
            'items.*.destinos_entrega.*.margen' => 'nullable|numeric|min:0|max:99.99',
            'items.*.costo_base' => 'required|numeric|min:0',
            'items.*.margen' => 'required|numeric|min:0',
            'items.*.nota' => 'nullable|string',
            'items.*.modelo' => 'nullable|string|max:255',
            'items.*.tipo' => 'nullable|string|in:catalogo,personalizado,externo',
            'items.*.producto_externo_id' => 'nullable|exists:productos_externos,id',
            'items.*.imagen' => 'sometimes|nullable',
            'items.*.imagen_eliminada' => 'sometimes|boolean',
            'items.*.proveedores' => 'nullable|array',
            'items.*.proveedores.*.proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'items.*.proveedores.*.nombre' => 'required|string|max:255',
            'items.*.proveedores.*.link' => 'nullable|string',
            'items.*.proveedores.*.precio' => 'nullable|numeric|min:0',
            'items.*.proveedores.*.notas' => 'nullable|string',
            'items.*.importacion_calculo' => 'nullable|array',

            'costos' => 'nullable|array',

            'costos.*.tipo' => 'required|string',
            'costos.*.descripcion' => 'nullable|string',
            'costos.*.imagen_evidencia' => 'nullable|string|max:7000000',
            'costos.*.destino_entrega' => 'nullable|string|max:150',
            'costos.*.monto' => 'required|numeric|min:0',
        ]);
        $this->ensureItemDestinosCantidades($request->input('items', []));

        if ($request->filled('delegado_id') && ! $request->user()->hasRole('superadmin')) {
            abort(403, 'Solo superadmin puede delegar la aprobación.');
        }

        $this->ensureSalesUser($request->integer('delegado_id') ?: null);
        $this->ensureSalesOrSuperadminUser($request->integer('delegado_cotizacion_id') ?: null);

        $cotizacion = null;

        DB::transaction(function () use ($request, &$cotizacion) {
            $numero = $this->service->generarNumero();
            $cliente = Cliente::findOrFail($request->cliente_id);
            $monedaId = $this->monedaIdParaPlantilla($request->integer('plantilla_id'), $request->integer('moneda_id'));
            $esAlquiler = $this->esPlantillaAlquilerId($request->integer('plantilla_id'));

            $cotizacion = Cotizacion::create([
                'numero' => $numero,
                'fecha' => $this->todayBusinessDate(),
                'titulo' => $request->titulo ?? 'Cotizacion'.$numero,
                'tipo_cambio' => 1, // luego lo conectamos a API
                'validez_dias' => $request->integer('validez_dias') ?: 10,
                'forma_pago' => $request->forma_pago ?? 'CRÉDITO 30 DÍAS',
                'adelanto' => $request->boolean('adelanto'),
                'adelanto_porcentaje' => $request->boolean('adelanto')
                    ? $request->input('adelanto_porcentaje')
                    : null,
                'cuota_mensual' => $request->boolean('cuota_mensual'),
                'cuota_mensual_meses' => max(1, min($request->integer('cuota_mensual_meses') ?: 12, 120)),
                'entrega_provincia' => $request->boolean('entrega_provincia'),
                'entrega_destino' => $request->boolean('entrega_provincia')
                    ? $request->input('entrega_destino')
                    : null,
                'entrega_multidestino' => $request->boolean('entrega_multidestino'),

                'cliente_id' => $cliente->id,
                'plantilla_id' => $request->plantilla_id,
                'plataforma_id' => $request->plataforma_id,
                'user_id' => $request->user()->id,
                'moneda_id' => $monedaId,
                'delegado_id' => $request->delegado_id,
                'delegado_cotizacion_id' => $request->delegado_cotizacion_id,

                'modo_distribucion' => $request->modo_distribucion ?? 'POR_ITEM',

                'subtotal' => 0,
                'igv' => 0,
                'total' => 0,

                // SNAPSHOT
                'cliente_nombre' => $cliente->nombre,
                'cliente_ruc' => $cliente->ruc,
                'cliente_contacto' => $request->cliente_contacto,
                'cliente_telefono' => $cliente->telefono,
                'cliente_correo' => $cliente->correo,

                // estado inicial (IMPORTANTE)
                'estado_cotizacion_id' => $this->estadoCotizacionId('borrador'),
            ]);

            // ITEMS
            foreach ($request->items as $index => $item) {
                $costoBase = (float) ($item['costo_base'] ?? 0);
                $margen = min((float) ($item['margen'] ?? 0), 99.99);
                $cantidad = (int) ($item['cantidad'] ?? 1);
                $valoresIniciales = $this->calcularValoresInicialesItem(
                    $costoBase,
                    $margen,
                    $cantidad,
                    isset($item['garantia_meses']) ? (int) $item['garantia_meses'] : null,
                    $esAlquiler
                );
                $itemData = [
                    'cotizacion_id' => $cotizacion->id,
                    'descripcion' => $item['descripcion'],
                    'cantidad' => $item['cantidad'],
                    'aplica_costos_adicionales' => $item['aplica_costos_adicionales'] ?? true,
                    'destino_entrega' => $request->boolean('entrega_multidestino') ? ($item['destino_entrega'] ?? null) : null,
                    'costo_base' => $item['costo_base'],
                    'margen' => $item['margen'],
                    'orden' => $index + 1,
                    'nota' => $item['nota'] ?? null,
                    'marca' => $item['marca'] ?? null,
                    'modelo' => $item['modelo'] ?? null,
                    'codigo' => $item['codigo'] ?? null,
                    'unidad_medida' => $item['unidad_medida'] ?? 'UND',
                    'garantia_meses' => $item['garantia_meses'] ?? null,
                    'disponibilidad_tipo' => $item['disponibilidad_tipo'] ?? 'stock',
                    'disponibilidad_dias' => $item['disponibilidad_dias'] ?? null,
                    'proveedor' => $this->primerProveedorNombre($item['proveedores'] ?? null, $item['proveedor'] ?? null),
                    'link_proveedor' => $this->primerProveedorLink($item['proveedores'] ?? null, $item['link_proveedor'] ?? null),
                    'producto_id' => $item['producto_id'] ?? null,
                    'tipo' => $item['tipo'] ?? 'personalizado',
                    'imagen' => $this->resolveCotizacionItemImagen($request, $index, $item),
                    'moneda_id' => $monedaId,
                    'plantilla_origen_id' => $request->plantilla_id,
                    'precio_incluye_igv' => $this->plantillaIncluyeIgv($request->integer('plantilla_id')),
                    'importacion_calculo' => $item['importacion_calculo'] ?? null,

                    // Valores calculados iniciales - recalcular() los refinará con costos adicionales
                    'costo_unitario' => $costoBase,
                    'precio_venta' => $valoresIniciales['precio_venta'],
                    'subtotal' => $valoresIniciales['subtotal'],
                    'costo_total' => $valoresIniciales['costo_total'],
                    'ganancia' => $valoresIniciales['ganancia'],
                    'stock' => 0,
                    'delegado_id' => $cotizacion->delegado_id,
                ];

                $itemData['producto_externo_id'] = $this->resolveProductoExternoId($itemData);

                $cotizacionItem = CotizacionItem::create($itemData);

                $this->syncItemProveedores($cotizacionItem, $item['proveedores'] ?? null);
                $this->syncItemDestinos($cotizacionItem, $item['destinos_entrega'] ?? null);
            }

            // COSTOS
            foreach ($request->costos ?? [] as $costo) {
                CotizacionCostosAdicional::create([
                    'cotizacion_id' => $cotizacion->id,
                    'tipo' => $costo['tipo'],
                    'descripcion' => $costo['descripcion'] ?? null,
                    'imagen_evidencia' => $costo['imagen_evidencia'] ?? null,
                    'destino_entrega' => $request->boolean('entrega_multidestino') ? ($costo['destino_entrega'] ?? null) : null,
                    'monto' => $costo['monto'],
                ]);
            }

            // RECALCULAR SOLO UNA VEZ
            $this->service->recalcular($cotizacion);
        });

        if (! $cotizacion) {
            return response()->json([
                'message' => 'Error al crear cotización',
            ], 500);
        }

        return response()->json([
            'message' => ' Cotizacion creada correctamente',
            'cotizacion' => $cotizacion->load([
                'items.productoExterno',
                'items.proveedores',
                'items.destinosEntrega',
                'costosAdicionales',
                'cliente',
                'plantilla',
                'moneda',
                'delegadoCotizacion',
            ]),
        ]);
    }

    public function updateCompleta(Request $request, int $id)
    {
        $cotizacion = Cotizacion::findOrFail($id);

        $request->validate([
            'cliente_id' => 'required|exists:clientes,id',
            'plantilla_id' => 'required|exists:plantillas,id',
            'plataforma_id' => 'required|exists:plataformas,id',
            'titulo' => 'required|string',
            'modo_distribucion' => 'nullable|in:POR_ITEM,POR_CANTIDAD',
            'moneda_id' => 'required|exists:monedas,id',
            'delegado_id' => 'nullable|exists:users,id',
            'delegado_cotizacion_id' => 'nullable|exists:users,id',
            'validez_dias' => 'nullable|integer|min:1|max:365',
            'estado_cotizacion_id' => 'nullable|exists:estado_cotizaciones,id',
            'forma_pago' => 'nullable|in:'.implode(',', self::FORMAS_PAGO),
            'adelanto' => 'sometimes|boolean',
            'adelanto_porcentaje' => 'nullable|numeric|min:0.01|max:99.99',
            'entrega_provincia' => 'sometimes|boolean',
            'entrega_destino' => 'nullable|string|max:150',
            'cliente_contacto' => 'nullable|string|max:255',
            'comentario' => 'nullable|string|max:1000',
            'last_known_updated_at' => 'nullable|date',

            'items' => 'required|array|min:1',

            'items.*.descripcion' => 'required|string',
            'items.*.cantidad' => 'required|numeric|min:1',
            'items.*.aplica_costos_adicionales' => 'sometimes|boolean',
            'items.*.destino_entrega' => 'nullable|string|max:150',
            'items.*.destinos_entrega' => 'nullable|array',
            'items.*.destinos_entrega.*.destino_entrega' => 'required|string|max:150',
            'items.*.destinos_entrega.*.detalle_variante' => 'nullable|string|max:255',
            'items.*.destinos_entrega.*.cantidad' => 'required|integer|min:1',
            'items.*.destinos_entrega.*.margen' => 'nullable|numeric|min:0|max:99.99',
            'items.*.costo_base' => 'required|numeric|min:0',
            'items.*.margen' => 'required|numeric|min:0',
            'items.*.nota' => 'nullable|string',
            'items.*.modelo' => 'nullable|string|max:255',
            'items.*.tipo' => 'nullable|string|in:catalogo,personalizado,externo',
            'items.*.producto_externo_id' => 'nullable|exists:productos_externos,id',
            'items.*.imagen' => 'sometimes|nullable',
            'items.*.imagen_eliminada' => 'sometimes|boolean',
            'items.*.proveedores' => 'nullable|array',
            'items.*.proveedores.*.proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'items.*.proveedores.*.nombre' => 'required|string|max:255',
            'items.*.proveedores.*.link' => 'nullable|string',
            'items.*.proveedores.*.precio' => 'nullable|numeric|min:0',
            'items.*.proveedores.*.notas' => 'nullable|string',
            'items.*.importacion_calculo' => 'nullable|array',

            'costos' => 'nullable|array',

            'costos.*.tipo' => 'required|string',
            'costos.*.descripcion' => 'nullable|string',
            'costos.*.imagen_evidencia' => 'nullable|string|max:7000000',
            'costos.*.destino_entrega' => 'nullable|string|max:150',
            'costos.*.monto' => 'required|numeric|min:0',
        ]);
        $this->ensureItemDestinosCantidades($request->input('items', []));

        $cliente = Cliente::findOrFail($request->cliente_id);
        $hasDelegadoKey = array_key_exists('delegado_id', $request->all());
        $hasDelegadoCotizacionKey = array_key_exists('delegado_cotizacion_id', $request->all());
        $requestedDelegadoId = $hasDelegadoKey
            ? ($request->filled('delegado_id') ? $request->integer('delegado_id') : null)
            : $cotizacion->delegado_id;
        $isChangingDelegado = $requestedDelegadoId !== ($cotizacion->delegado_id ? (int) $cotizacion->delegado_id : null);

        if ($isChangingDelegado && ! $request->user()->hasRole('superadmin')) {
            abort(403, 'Solo superadmin puede delegar la aprobación.');
        }

        if ($cotizacion->delegado_id && $isChangingDelegado) {
            abort(403, 'El delegado ya fue asignado para esta cotización y no puede cambiarse.');
        }

        $delegadoId = $requestedDelegadoId;
        $delegadoCotizacionId = $hasDelegadoCotizacionKey
            ? $request->delegado_cotizacion_id
            : $cotizacion->delegado_cotizacion_id;

        $this->ensureCanEditCotizacion($request, $cotizacion);
        $this->ensureSalesUser($delegadoId);
        $this->ensureSalesOrSuperadminUser($delegadoCotizacionId);

        $estadoAnterior = (int) $cotizacion->estado_cotizacion_id;

        DB::transaction(function () use ($request, &$cotizacion, $cliente, $delegadoId, $delegadoCotizacionId, $estadoAnterior) {
            $cotizacion = Cotizacion::whereKey($cotizacion->id)->lockForUpdate()->firstOrFail();
            $this->ensureCotizacionWasNotUpdatedConcurrently($request, $cotizacion);
            $this->ensureCanEditCotizacion($request, $cotizacion);

            $monedaId = $this->monedaIdParaPlantilla($request->integer('plantilla_id'), $request->integer('moneda_id'));
            $esAlquiler = $this->esPlantillaAlquilerId($request->integer('plantilla_id'));

            // UPDATE HEADER
            $cotizacion->update([
                'cliente_id' => $cliente->id,
                'cliente_nombre' => $cliente->nombre,
                'cliente_ruc' => $cliente->ruc,
                'cliente_contacto' => $request->has('cliente_contacto')
                    ? $request->cliente_contacto
                    : $cotizacion->cliente_contacto,
                'cliente_telefono' => $cliente->telefono,
                'cliente_correo' => $cliente->correo,
                'plantilla_id' => $request->plantilla_id,
                'plataforma_id' => $request->plataforma_id,
                'moneda_id' => $monedaId,
                'modo_distribucion' => $request->modo_distribucion,
                'titulo' => $request->titulo,
                'validez_dias' => $request->integer('validez_dias') ?: $cotizacion->validez_dias,
                'subtotal' => 0,
                'igv' => 0,
                'total' => 0,
                'estado_cotizacion_id' => $cotizacion->estado_cotizacion_id,
                'delegado_id' => $delegadoId,
                'delegado_cotizacion_id' => $delegadoCotizacionId,
                'forma_pago' => $request->forma_pago ?? $cotizacion->forma_pago,
                'adelanto' => $request->boolean('adelanto'),
                'adelanto_porcentaje' => $request->boolean('adelanto')
                    ? $request->input('adelanto_porcentaje')
                    : null,
                'entrega_provincia' => $request->boolean('entrega_provincia'),
                'entrega_destino' => $request->boolean('entrega_provincia')
                    ? $request->input('entrega_destino')
                    : null,
                'entrega_multidestino' => $request->boolean('entrega_multidestino'),
            ]);

            // ELIMINAR SNAPSHOT VIEJO
            $cotizacion->items()->delete();
            $cotizacion->costosAdicionales()->delete();

            // RECREAR ITEMS
            foreach ($request->items as $index => $item) {
                $costoBase = (float) ($item['costo_base'] ?? 0);
                $margen = min((float) ($item['margen'] ?? 0), 99.99);
                $cantidad = (int) ($item['cantidad'] ?? 1);
                $valoresIniciales = $this->calcularValoresInicialesItem(
                    $costoBase,
                    $margen,
                    $cantidad,
                    isset($item['garantia_meses']) ? (int) $item['garantia_meses'] : null,
                    $esAlquiler
                );
                $itemData = [
                    'cotizacion_id' => $cotizacion->id,
                    'descripcion' => $item['descripcion'],
                    'cantidad' => $item['cantidad'],
                    'aplica_costos_adicionales' => $item['aplica_costos_adicionales'] ?? true,
                    'destino_entrega' => $request->boolean('entrega_multidestino') ? ($item['destino_entrega'] ?? null) : null,
                    'costo_base' => $item['costo_base'],
                    'margen' => $item['margen'],
                    'orden' => $index + 1,
                    'nota' => $item['nota'] ?? null,
                    'marca' => $item['marca'] ?? null,
                    'modelo' => $item['modelo'] ?? null,
                    'codigo' => $item['codigo'] ?? null,
                    'unidad_medida' => $item['unidad_medida'] ?? 'UND',
                    'garantia_meses' => $item['garantia_meses'] ?? null,
                    'disponibilidad_tipo' => $item['disponibilidad_tipo'] ?? 'stock',
                    'disponibilidad_dias' => $item['disponibilidad_dias'] ?? null,
                    'proveedor' => $this->primerProveedorNombre($item['proveedores'] ?? null, $item['proveedor'] ?? null),
                    'link_proveedor' => $this->primerProveedorLink($item['proveedores'] ?? null, $item['link_proveedor'] ?? null),
                    'producto_id' => $item['producto_id'] ?? null,
                    'tipo' => $item['tipo'] ?? 'personalizado',
                    'imagen' => $this->resolveCotizacionItemImagen($request, $index, $item),
                    'moneda_id' => $monedaId,
                    'plantilla_origen_id' => $request->plantilla_id,
                    'precio_incluye_igv' => $this->plantillaIncluyeIgv($request->integer('plantilla_id')),

                    // Valores calculados iniciales - recalcular() los refinará con costos adicionales
                    'costo_unitario' => $costoBase,
                    'precio_venta' => $valoresIniciales['precio_venta'],
                    'subtotal' => $valoresIniciales['subtotal'],
                    'costo_total' => $valoresIniciales['costo_total'],
                    'ganancia' => $valoresIniciales['ganancia'],
                    'stock' => 0,
                    'importacion_calculo' => $item['importacion_calculo'] ?? null,
                ];

                $itemData['producto_externo_id'] = $this->resolveProductoExternoId($itemData);

                $cotizacionItem = CotizacionItem::create($itemData);

                $this->syncItemProveedores($cotizacionItem, $item['proveedores'] ?? null);
                $this->syncItemDestinos($cotizacionItem, $item['destinos_entrega'] ?? null);
            }

            // RECREAR COSTOS
            foreach ($request->costos ?? [] as $costo) {
                CotizacionCostosAdicional::create([
                    'cotizacion_id' => $cotizacion->id,
                    'tipo' => $costo['tipo'],
                    'descripcion' => $costo['descripcion'] ?? null,
                    'imagen_evidencia' => $costo['imagen_evidencia'] ?? null,
                    'destino_entrega' => $request->boolean('entrega_multidestino') ? ($costo['destino_entrega'] ?? null) : null,
                    'monto' => $costo['monto'],
                ]);
            }

            // RECALCULAR
            $this->service->recalcular($cotizacion);
            $this->reenviarSiEstabaRechazada($request, $cotizacion, $estadoAnterior);

            $cotizacion->refresh();
        });

        return response()->json([
            'message' => 'Cotización actualizada',
            'cotizacion' => $cotizacion->load([
                'items.productoExterno',
                'items.proveedores',
                'items.destinosEntrega',
                'costosAdicionales',
                'cliente',
                'plantilla',
                'moneda',
                'delegadoCotizacion',
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCotizacionProposalPayload(Request $request, Cotizacion $cotizacion): array
    {
        $data = $request->validate($this->cotizacionProposalRules());
        $this->ensureItemDestinosCantidades($data['items'] ?? []);
        $cliente = Cliente::findOrFail($data['cliente_id']);

        $data['cliente_nombre'] = $cliente->nombre;
        $data['cliente_ruc'] = $cliente->ruc;
        $data['cliente_contacto'] = array_key_exists('cliente_contacto', $data)
            ? $data['cliente_contacto']
            : $cotizacion->cliente_contacto;
        $data['entrega_provincia'] = (bool) ($data['entrega_provincia'] ?? false);
        $data['adelanto'] = (bool) ($data['adelanto'] ?? false);
        $data['adelanto_porcentaje'] = $data['adelanto']
            ? ($data['adelanto_porcentaje'] ?? null)
            : null;
        $data['cuota_mensual'] = (bool) ($data['cuota_mensual'] ?? false);
        $data['cuota_mensual_meses'] = max(
            1,
            min((int) ($data['cuota_mensual_meses'] ?? 12), 120),
        );
        $data['entrega_destino'] = $data['entrega_provincia']
            ? ($data['entrega_destino'] ?? null)
            : null;
        $data['entrega_multidestino'] = (bool) ($data['entrega_multidestino'] ?? false);
        $data['cliente_telefono'] = $cliente->telefono;
        $data['cliente_correo'] = $cliente->correo;

        foreach ($data['items'] as $index => $item) {
            $item['imagen'] = $this->resolveCotizacionItemImagen($request, $index, $item);
            $item['proveedor'] = $this->primerProveedorNombre($item['proveedores'] ?? null, $item['proveedor'] ?? null);
            $item['link_proveedor'] = $this->primerProveedorLink($item['proveedores'] ?? null, $item['link_proveedor'] ?? null);
            $data['items'][$index] = $item;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCotizacionSnapshot(Cotizacion $cotizacion): array
    {
        $cotizacion->loadMissing([
            'items.proveedores',
            'items.destinosEntrega',
            'costosAdicionales',
            'cliente',
            'plantilla',
            'moneda',
            'estadoCotizacion',
            'user',
            'delegado',
            'delegadoCotizacion',
        ]);

        return [
            'cotizacion' => $cotizacion->only([
                'id',
                'numero',
                'fecha',
                'validez_dias',
                'forma_pago',
                'adelanto',
                'adelanto_porcentaje',
                'cuota_mensual',
                'cuota_mensual_meses',
                'entrega_provincia',
                'entrega_destino',
                'entrega_multidestino',
                'tipo_cambio',
                'titulo',
                'modo_distribucion',
                'moneda_id',
                'subtotal',
                'igv',
                'total',
                'ganancia',
                'total_gasto',
                'cliente_id',
                'plantilla_id',
                'estado_cotizacion_id',
                'user_id',
                'plataforma_id',
                'cliente_nombre',
                'cliente_ruc',
                'cliente_contacto',
                'cliente_telefono',
                'cliente_correo',
                'delegado_id',
                'delegado_cotizacion_id',
            ]),
            'items' => $cotizacion->items
                ->sortBy('orden')
                ->values()
                ->map(fn (CotizacionItem $item): array => [
                    ...$item->only([
                        'descripcion',
                        'cantidad',
                        'aplica_costos_adicionales',
                        'destino_entrega',
                        'nota',
                        'marca',
                        'modelo',
                        'codigo',
                        'unidad_medida',
                        'disponibilidad',
                        'costo_unitario',
                        'costo_base',
                        'margen',
                        'precio_venta',
                        'subtotal',
                        'imagen',
                        'orden',
                        'producto_id',
                        'producto_externo_id',
                        'tipo',
                        'estado_cotizacion_item_id',
                        'costo_total',
                        'ganancia',
                        'garantia_meses',
                        'disponibilidad_tipo',
                        'disponibilidad_dias',
                        'proveedor',
                        'link_proveedor',
                        'stock',
                        'importacion_calculo',
                    ]),
                    'proveedores' => $item->proveedores
                        ->sortBy('orden')
                        ->values()
                        ->map(fn (CotizacionItemProveedor $proveedor): array => $proveedor->only([
                            'nombre',
                            'link',
                            'precio',
                            'notas',
                            'orden',
                        ]))
                        ->all(),
                    'destinos_entrega' => $item->destinosEntrega
                        ->values()
                        ->map(fn (CotizacionItemDestino $destino): array => $destino->only([
                            'destino_entrega',
                            'detalle_variante',
                            'cantidad',
                            'margen',
                            'costo_unitario',
                            'precio_venta',
                            'subtotal',
                            'costo_total',
                            'ganancia',
                        ]))
                        ->all(),
                ])
                ->all(),
            'costos' => $cotizacion->costosAdicionales
                ->map(fn (CotizacionCostosAdicional $costo): array => $costo->only([
                    'tipo',
                    'descripcion',
                    'imagen_evidencia',
                    'destino_entrega',
                    'monto',
                ]))
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCotizacionEditablePayload(Cotizacion $cotizacion): array
    {
        $snapshot = $this->buildCotizacionSnapshot($cotizacion);
        return $this->buildCotizacionEditablePayloadFromSnapshot($snapshot);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function buildCotizacionEditablePayloadFromSnapshot(array $snapshot): array
    {
        $header = $snapshot['cotizacion'];

        return [
            'cliente_id' => $header['cliente_id'],
            'plantilla_id' => $header['plantilla_id'],
            'plataforma_id' => $header['plataforma_id'],
            'titulo' => $header['titulo'],
            'modo_distribucion' => $header['modo_distribucion'],
            'moneda_id' => $header['moneda_id'],
            'delegado_id' => $header['delegado_id'],
            'delegado_cotizacion_id' => null,
            'validez_dias' => $header['validez_dias'],
            'forma_pago' => $header['forma_pago'],
            'adelanto' => $header['adelanto'] ?? false,
            'adelanto_porcentaje' => $header['adelanto_porcentaje'] ?? null,
            'entrega_provincia' => $header['entrega_provincia'] ?? false,
            'entrega_destino' => $header['entrega_destino'] ?? null,
            'entrega_multidestino' => $header['entrega_multidestino'] ?? false,
            'cliente_contacto' => $header['cliente_contacto'],
            'items' => $snapshot['items'],
            'costos' => $snapshot['costos'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function modificacionTocaMontos(Cotizacion $cotizacion, array $payload): bool
    {
        if (empty($payload['items']) || ! is_array($payload['items'])) {
            return true;
        }

        $snapshot = $this->buildCotizacionSnapshot($cotizacion);

        return $this->firmaMonetariaCotizacion($snapshot['cotizacion'], $snapshot['items'], $snapshot['costos'])
            !== $this->firmaMonetariaCotizacion($payload, $payload['items'], $payload['costos'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $costos
     * @return array<string, mixed>
     */
    private function firmaMonetariaCotizacion(array $header, array $items, array $costos): array
    {
        return [
            'header' => [
                'plantilla_id' => $this->normalizarEnteroFirma($header['plantilla_id'] ?? null),
                'moneda_id' => $this->normalizarEnteroFirma($header['moneda_id'] ?? null),
                'modo_distribucion' => $header['modo_distribucion'] ?? null,
                'adelanto' => (bool) ($header['adelanto'] ?? false),
                'adelanto_porcentaje' => $this->normalizarNumeroFirma($header['adelanto_porcentaje'] ?? null),
                'entrega_provincia' => (bool) ($header['entrega_provincia'] ?? false),
                'entrega_destino' => $this->normalizarTextoFirma($header['entrega_destino'] ?? null),
                'entrega_multidestino' => (bool) ($header['entrega_multidestino'] ?? false),
            ],
            'items' => $this->firmasMonetariasItems($items),
            'costos' => $this->firmasMonetariasCostos($costos),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function firmasMonetariasItems(array $items): array
    {
        $firmas = array_map(function (array $item): array {
            $proveedores = array_map(fn (array $proveedor): array => [
                'nombre' => $this->normalizarTextoFirma($proveedor['nombre'] ?? null),
                'precio' => $this->normalizarNumeroFirma($proveedor['precio'] ?? null),
            ], $item['proveedores'] ?? []);

            usort($proveedores, fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));

            $destinos = array_map(fn (array $destino): array => [
                'destino_entrega' => $this->normalizarTextoFirma($destino['destino_entrega'] ?? null),
                'cantidad' => $this->normalizarNumeroFirma($destino['cantidad'] ?? null),
                'margen' => $this->normalizarNumeroFirma($destino['margen'] ?? null),
            ], $item['destinos_entrega'] ?? []);

            usort($destinos, fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));

            return [
                'cantidad' => $this->normalizarNumeroFirma($item['cantidad'] ?? null),
                'aplica_costos_adicionales' => (bool) ($item['aplica_costos_adicionales'] ?? true),
                'destino_entrega' => $this->normalizarTextoFirma($item['destino_entrega'] ?? null),
                'costo_base' => $this->normalizarNumeroFirma($item['costo_base'] ?? null),
                'margen' => $this->normalizarNumeroFirma($item['margen'] ?? null),
                'garantia_meses' => $this->normalizarEnteroFirma($item['garantia_meses'] ?? null),
                'producto_id' => $this->normalizarEnteroFirma($item['producto_id'] ?? null),
                'producto_externo_id' => $this->normalizarEnteroFirma($item['producto_externo_id'] ?? null),
                'importacion_calculo' => $this->normalizarValorFirma($item['importacion_calculo'] ?? null),
                'proveedores' => $proveedores,
                'destinos_entrega' => $destinos,
            ];
        }, $items);

        usort($firmas, fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));

        return $firmas;
    }

    /**
     * @param  array<int, array<string, mixed>>  $costos
     * @return array<int, array<string, mixed>>
     */
    private function firmasMonetariasCostos(array $costos): array
    {
        $firmas = array_map(fn (array $costo): array => [
            'tipo' => $this->normalizarTextoFirma($costo['tipo'] ?? null),
            'destino_entrega' => $this->normalizarTextoFirma($costo['destino_entrega'] ?? null),
            'monto' => $this->normalizarNumeroFirma($costo['monto'] ?? null),
        ], $costos);

        usort($firmas, fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));

        return $firmas;
    }

    private function normalizarNumeroFirma(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 4, '.', '');
    }

    private function normalizarEnteroFirma(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function normalizarTextoFirma(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim(mb_strtolower((string) $value));

        return $text === '' ? null : $text;
    }

    private function normalizarValorFirma(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value);

            return array_map(fn (mixed $item): mixed => $this->normalizarValorFirma($item), $value);
        }

        if (is_numeric($value)) {
            return $this->normalizarNumeroFirma($value);
        }

        if (is_string($value)) {
            return $this->normalizarTextoFirma($value);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyCotizacionProposalPayload(Request $request, Cotizacion $cotizacion, array $payload): void
    {
        $cliente = Cliente::findOrFail($payload['cliente_id']);
        $delegadoId = $payload['delegado_id'] ?? $cotizacion->delegado_id;
        $delegadoCotizacionId = array_key_exists('delegado_cotizacion_id', $payload)
            ? $payload['delegado_cotizacion_id']
            : $cotizacion->delegado_cotizacion_id;
        $plantillaId = (int) $payload['plantilla_id'];
        $monedaId = $this->monedaIdParaPlantilla($plantillaId, (int) $payload['moneda_id']);
        $esAlquiler = $this->esPlantillaAlquilerId($plantillaId);

        $this->ensureSalesUser($delegadoId ? (int) $delegadoId : null);
        $this->ensureSalesOrSuperadminUser($delegadoCotizacionId ? (int) $delegadoCotizacionId : null);

        $cotizacion->update([
            'fecha' => $this->todayBusinessDate(),
            'cliente_id' => $cliente->id,
            'cliente_nombre' => $cliente->nombre,
            'cliente_ruc' => $cliente->ruc,
            'cliente_contacto' => $payload['cliente_contacto'] ?? $cotizacion->cliente_contacto,
            'cliente_telefono' => $cliente->telefono,
            'cliente_correo' => $cliente->correo,
            'plantilla_id' => $plantillaId,
            'plataforma_id' => $payload['plataforma_id'],
            'moneda_id' => $monedaId,
            'modo_distribucion' => $payload['modo_distribucion'] ?? $cotizacion->modo_distribucion,
            'titulo' => $payload['titulo'],
            'validez_dias' => (int) ($payload['validez_dias'] ?? $cotizacion->validez_dias),
            'subtotal' => 0,
            'igv' => 0,
            'total' => 0,
            'estado_cotizacion_id' => $this->estadoCotizacionId('aprobada'),
            'delegado_id' => $delegadoId,
            'delegado_cotizacion_id' => $delegadoCotizacionId,
            'forma_pago' => $payload['forma_pago'] ?? $cotizacion->forma_pago,
            'adelanto' => (bool) ($payload['adelanto'] ?? false),
            'adelanto_porcentaje' => ! empty($payload['adelanto'])
                ? ($payload['adelanto_porcentaje'] ?? null)
                : null,
            'cuota_mensual' => (bool) ($payload['cuota_mensual'] ?? false),
            'cuota_mensual_meses' => max(1, min((int) ($payload['cuota_mensual_meses'] ?? 12), 120)),
            'entrega_provincia' => (bool) ($payload['entrega_provincia'] ?? false),
            'entrega_destino' => ! empty($payload['entrega_provincia'])
                ? ($payload['entrega_destino'] ?? null)
                : null,
            'entrega_multidestino' => (bool) ($payload['entrega_multidestino'] ?? false),
        ]);

        $cotizacion->items()->delete();
        $cotizacion->costosAdicionales()->delete();

        foreach ($payload['items'] as $index => $item) {
            $costoBase = (float) ($item['costo_base'] ?? 0);
            $margen = min((float) ($item['margen'] ?? 0), 99.99);
            $cantidad = (int) ($item['cantidad'] ?? 1);
            $valoresIniciales = $this->calcularValoresInicialesItem(
                $costoBase,
                $margen,
                $cantidad,
                isset($item['garantia_meses']) ? (int) $item['garantia_meses'] : null,
                $esAlquiler
            );

            $itemData = [
                'cotizacion_id' => $cotizacion->id,
                'descripcion' => $item['descripcion'],
                'cantidad' => $cantidad,
                'aplica_costos_adicionales' => $item['aplica_costos_adicionales'] ?? true,
                'destino_entrega' => ! empty($payload['entrega_multidestino']) ? ($item['destino_entrega'] ?? null) : null,
                'costo_base' => $costoBase,
                'margen' => $margen,
                'orden' => $index + 1,
                'nota' => $item['nota'] ?? null,
                'marca' => $item['marca'] ?? null,
                'modelo' => $item['modelo'] ?? null,
                'codigo' => $item['codigo'] ?? null,
                'unidad_medida' => $item['unidad_medida'] ?? 'UND',
                'garantia_meses' => $item['garantia_meses'] ?? null,
                'disponibilidad_tipo' => $item['disponibilidad_tipo'] ?? 'stock',
                'disponibilidad_dias' => $item['disponibilidad_dias'] ?? null,
                'proveedor' => $this->primerProveedorNombre($item['proveedores'] ?? null, $item['proveedor'] ?? null),
                'link_proveedor' => $this->primerProveedorLink($item['proveedores'] ?? null, $item['link_proveedor'] ?? null),
                'producto_id' => $item['producto_id'] ?? null,
                'producto_externo_id' => $item['producto_externo_id'] ?? null,
                'tipo' => $item['tipo'] ?? 'personalizado',
                'imagen' => $this->resolveCotizacionItemImagenFromPayload($item),
                'moneda_id' => $monedaId,
                'plantilla_origen_id' => $plantillaId,
                'precio_incluye_igv' => $this->plantillaIncluyeIgv($plantillaId),
                'importacion_calculo' => $item['importacion_calculo'] ?? null,
                'costo_unitario' => $costoBase,
                'precio_venta' => $valoresIniciales['precio_venta'],
                'subtotal' => $valoresIniciales['subtotal'],
                'costo_total' => $valoresIniciales['costo_total'],
                'ganancia' => $valoresIniciales['ganancia'],
                'stock' => $item['stock'] ?? 0,
            ];

            $itemData['producto_externo_id'] = $this->resolveProductoExternoId($itemData);

            $cotizacionItem = CotizacionItem::create($itemData);
            $this->syncItemProveedores($cotizacionItem, $item['proveedores'] ?? null);
            $this->syncItemDestinos($cotizacionItem, $item['destinos_entrega'] ?? null);
        }

        foreach ($payload['costos'] ?? [] as $costo) {
            CotizacionCostosAdicional::create([
                'cotizacion_id' => $cotizacion->id,
                'tipo' => $costo['tipo'],
                'descripcion' => $costo['descripcion'] ?? null,
                'imagen_evidencia' => $costo['imagen_evidencia'] ?? null,
                'destino_entrega' => ! empty($payload['entrega_multidestino']) ? ($costo['destino_entrega'] ?? null) : null,
                'monto' => $costo['monto'],
            ]);
        }

        $this->service->recalcular($cotizacion);
    }

    /**
     * @return array<string, string>
     */
    private function cotizacionProposalRules(): array
    {
        return [
            'cliente_id' => 'required|exists:clientes,id',
            'plantilla_id' => 'required|exists:plantillas,id',
            'plataforma_id' => 'required|exists:plataformas,id',
            'titulo' => 'required|string',
            'modo_distribucion' => 'nullable|in:POR_ITEM,POR_CANTIDAD',
            'moneda_id' => 'required|exists:monedas,id',
            'delegado_id' => 'nullable|exists:users,id',
            'delegado_cotizacion_id' => 'nullable|exists:users,id',
            'validez_dias' => 'nullable|integer|min:1|max:365',
            'forma_pago' => 'nullable|in:'.implode(',', self::FORMAS_PAGO),
            'adelanto' => 'sometimes|boolean',
            'adelanto_porcentaje' => 'nullable|numeric|min:0.01|max:99.99',
            'cuota_mensual' => 'sometimes|boolean',
            'cuota_mensual_meses' => 'nullable|integer|min:1|max:120',
            'entrega_provincia' => 'sometimes|boolean',
            'entrega_destino' => 'nullable|string|max:150',
            'entrega_multidestino' => 'sometimes|boolean',
            'cliente_contacto' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.descripcion' => 'required|string',
            'items.*.cantidad' => 'required|numeric|min:1',
            'items.*.aplica_costos_adicionales' => 'sometimes|boolean',
            'items.*.destino_entrega' => 'nullable|string|max:150',
            'items.*.destinos_entrega' => 'nullable|array',
            'items.*.destinos_entrega.*.destino_entrega' => 'required|string|max:150',
            'items.*.destinos_entrega.*.detalle_variante' => 'nullable|string|max:255',
            'items.*.destinos_entrega.*.cantidad' => 'required|integer|min:1',
            'items.*.destinos_entrega.*.margen' => 'nullable|numeric|min:0|max:99.99',
            'items.*.costo_base' => 'required|numeric|min:0',
            'items.*.margen' => 'required|numeric|min:0',
            'items.*.nota' => 'nullable|string',
            'items.*.modelo' => 'nullable|string|max:255',
            'items.*.marca' => 'nullable|string|max:255',
            'items.*.codigo' => 'nullable|string|max:255',
            'items.*.unidad_medida' => 'nullable|string|max:50',
            'items.*.garantia_meses' => 'nullable|integer|min:0|max:255',
            'items.*.disponibilidad_tipo' => 'nullable|in:stock,importacion',
            'items.*.disponibilidad_dias' => 'nullable|integer|min:1|max:200',
            'items.*.proveedor' => 'nullable|string|max:255',
            'items.*.link_proveedor' => 'nullable|string',
            'items.*.stock' => 'nullable|integer|min:0',
            'items.*.tipo' => 'nullable|string|in:catalogo,personalizado,externo',
            'items.*.producto_id' => 'nullable|exists:productos,id',
            'items.*.producto_externo_id' => 'nullable|exists:productos_externos,id',
            'items.*.imagen' => 'sometimes|nullable',
            'items.*.imagen_eliminada' => 'sometimes|boolean',
            'items.*.proveedores' => 'nullable|array',
            'items.*.proveedores.*.proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'items.*.proveedores.*.nombre' => 'required|string|max:255',
            'items.*.proveedores.*.link' => 'nullable|string',
            'items.*.proveedores.*.precio' => 'nullable|numeric|min:0',
            'items.*.proveedores.*.notas' => 'nullable|string',
            'items.*.importacion_calculo' => 'nullable|array',
            'costos' => 'nullable|array',
            'costos.*.tipo' => 'required|string',
            'costos.*.descripcion' => 'nullable|string',
            'costos.*.imagen_evidencia' => 'nullable|string|max:7000000',
            'costos.*.destino_entrega' => 'nullable|string|max:150',
            'costos.*.monto' => 'required|numeric|min:0',
        ];
    }

    private function ensureSalesUser(?int $userId): void
    {
        if (! $userId) {
            return;
        }

        if (! User::role('ventas')->whereKey($userId)->exists()) {
            abort(422, 'El delegado de cotización debe tener rol de ventas.');
        }
    }

    private function ensureSalesOrSuperadminUser(?int $userId): void
    {
        if (! $userId) {
            return;
        }

        if (! User::role(['ventas', 'superadmin'])->whereKey($userId)->exists()) {
            abort(422, 'El delegado de edicion debe tener rol de ventas o superadmin.');
        }
    }

    private function buildCotizacionPdfFilename(Cotizacion $cotizacion, ?string $version = null): string
    {
        $fecha = Carbon::parse($cotizacion->fecha ?? $cotizacion->created_at)->format('Y-m-d');

        $cliente = $this->sanitizePdfFilenamePart($cotizacion->cliente_nombre ?? 'Cliente');
        $titulo = $this->sanitizePdfFilenamePart($cotizacion->titulo ?? 'Cotizacion');

        $versionSuffix = filled($version) ? " - {$version}" : '';

        return "{$fecha} COT. N-{$cotizacion->numero}{$versionSuffix} - {$cliente} - {$titulo}.pdf";
    }

    private function buildUtf8AttachmentDisposition(string $filename): string
    {
        $fallback = $this->buildAsciiPdfFilenameFallback($filename);

        return sprintf(
            'attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $fallback,
            rawurlencode($filename)
        );
    }

    private function buildAsciiPdfFilenameFallback(string $filename): string
    {
        $fallback = Str::ascii($filename);
        $fallback = preg_replace('/[^\x20-\x7E]+/', '', $fallback) ?? $fallback;
        $fallback = str_replace(['\\', '"'], ['_', "'"], $fallback);

        return trim($fallback) ?: 'cotizacion.pdf';
    }

    private function sanitizePdfFilenamePart(string $value): string
    {
        $value = preg_replace('/[\\\\\/:*?"<>|]+/', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }

    private function resolveCotizacionPdfView(string $formatoPdf): string
    {
        $fallback = 'pdfs.cotizaciones.willatec-dolares';
        $formatoPdf = trim($formatoPdf);
        $formatoPdf = match ($formatoPdf) {
            'willatec-dolares', 'willatec-soles', 'willatec-soles-estado' => 'willatec-soles',
            'gsd-privado' => 'alquiler-privado',
            'gsd-estado' => 'alquiler-estado',
            default => $formatoPdf,
        };

        if (! preg_match('/^[A-Za-z0-9_-]+$/', $formatoPdf)) {
            return $fallback;
        }

        $vista = 'pdfs.cotizaciones.'.$formatoPdf;
        $basePath = realpath(resource_path('views/pdfs/cotizaciones'));
        $viewPath = realpath(resource_path("views/pdfs/cotizaciones/{$formatoPdf}.blade.php"));

        if (
            ! $basePath ||
            ! $viewPath ||
            ! str_starts_with($viewPath, $basePath.DIRECTORY_SEPARATOR) ||
            ! view()->exists($vista) ||
            trim((string) file_get_contents($viewPath)) === ''
        ) {
            return $fallback;
        }

        return $vista;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $proveedores
     */
    private function syncItemProveedores(CotizacionItem $item, ?array $proveedores): void
    {
        if ($proveedores === null) {
            if ($item->proveedor) {
                $proveedores = [[
                    'nombre' => $item->proveedor,
                    'link' => $item->link_proveedor,
                ]];
            } else {
                return;
            }
        }

        $proveedores = $this->normalizeProveedores($proveedores);

        $item->proveedores()->delete();

        foreach ($proveedores as $index => $proveedor) {
            CotizacionItemProveedor::create([
                'cotizacion_item_id' => $item->id,
                'proveedor_id' => $proveedor['proveedor_id'],
                'nombre' => $proveedor['nombre'],
                'link' => $proveedor['link'],
                'precio' => $proveedor['precio'],
                'notas' => $proveedor['notas'],
                'orden' => $index + 1,
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $destinos
     */
    private function syncItemDestinos(CotizacionItem $item, ?array $destinos): void
    {
        $item->destinosEntrega()->delete();

        if (! $destinos) {
            return;
        }

        foreach ($destinos as $destino) {
            $nombre = trim((string) ($destino['destino_entrega'] ?? ''));
            $cantidad = (int) ($destino['cantidad'] ?? 0);

            if ($nombre === '' || $cantidad <= 0) {
                continue;
            }

            $item->destinosEntrega()->create([
                'destino_entrega' => $nombre,
                'detalle_variante' => trim((string) ($destino['detalle_variante'] ?? '')) ?: null,
                'cantidad' => $cantidad,
                'margen' => array_key_exists('margen', $destino) && $destino['margen'] !== null && $destino['margen'] !== ''
                    ? min((float) $destino['margen'], 99.99)
                    : null,
                'costo_unitario' => (float) ($destino['costo_unitario'] ?? 0),
                'precio_venta' => (float) ($destino['precio_venta'] ?? 0),
                'subtotal' => (float) ($destino['subtotal'] ?? 0),
                'costo_total' => (float) ($destino['costo_total'] ?? 0),
                'ganancia' => (float) ($destino['ganancia'] ?? 0),
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function ensureItemDestinosCantidades(array $items): void
    {
        foreach ($items as $index => $item) {
            $destinos = $item['destinos_entrega'] ?? [];
            if (! is_array($destinos) || count($destinos) === 0) {
                continue;
            }

            $cantidadItem = (int) ($item['cantidad'] ?? 0);
            $cantidadDestinos = collect($destinos)->sum(fn ($destino) => (int) ($destino['cantidad'] ?? 0));

            if ($cantidadItem !== $cantidadDestinos) {
                throw ValidationException::withMessages([
                    "items.$index.destinos_entrega" => "La suma de cantidades por destino ({$cantidadDestinos}) debe coincidir con la cantidad del item ({$cantidadItem}).",
                ]);
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $proveedores
     */
    private function primerProveedorNombre(?array $proveedores, ?string $fallback): ?string
    {
        return $this->normalizeProveedores($proveedores)[0]['nombre'] ?? $fallback;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $proveedores
     */
    private function primerProveedorLink(?array $proveedores, ?string $fallback): ?string
    {
        return $this->normalizeProveedores($proveedores)[0]['link'] ?? $fallback;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $proveedores
     * @return array<int, array{proveedor_id: ?int, nombre: string, link: ?string, precio: ?float, notas: ?string}>
     */
    private function normalizeProveedores(?array $proveedores): array
    {
        if (! $proveedores) {
            return [];
        }

        $catalogo = Proveedor::query()
            ->where('activo', true)
            ->get(['id', 'nombre'])
            ->mapWithKeys(fn (Proveedor $proveedor): array => [
                $this->normalizeProveedorKey($proveedor->nombre) => $proveedor,
            ]);

        return collect($proveedores)
            ->map(function (array $proveedor) use ($catalogo): ?array {
                $nombre = trim((string) ($proveedor['nombre'] ?? ''));

                if ($nombre === '') {
                    return null;
                }

                $proveedorId = isset($proveedor['proveedor_id']) && (int) $proveedor['proveedor_id'] > 0
                    ? (int) $proveedor['proveedor_id']
                    : null;
                $proveedorCatalogo = $proveedorId
                    ? Proveedor::query()->whereKey($proveedorId)->first(['id', 'nombre'])
                    : $catalogo->get($this->normalizeProveedorKey($nombre));

                return [
                    'proveedor_id' => $proveedorCatalogo?->id,
                    'nombre' => $proveedorCatalogo?->nombre ?: $nombre,
                    'link' => isset($proveedor['link']) ? trim((string) $proveedor['link']) ?: null : null,
                    'precio' => isset($proveedor['precio']) ? (float) $proveedor['precio'] : null,
                    'notas' => isset($proveedor['notas']) ? trim((string) $proveedor['notas']) ?: null : null,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function normalizeProveedorKey(?string $value): string
    {
        $normalized = trim((string) $value);
        $normalized = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $normalized) ?: $normalized;
        $normalized = preg_replace('/[^a-z0-9]+/i', '', $normalized) ?? '';

        return strtolower($normalized);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function resolveProductoExternoId(array $item): ?int
    {
        if (! empty($item['producto_id'])) {
            return null;
        }

        if (! empty($item['producto_externo_id'])) {
            return (int) $item['producto_externo_id'];
        }

        $codigo = trim((string) ($item['codigo'] ?? ''));
        $modelo = trim((string) ($item['modelo'] ?? ''));
        $marca = trim((string) ($item['marca'] ?? ''));
        $identificadores = array_values(array_unique(array_filter([$codigo, $modelo])));

        // Reutiliza registros antiguos aunque el proveedor cambie o el modelo
        // haya sido guardado historicamente dentro del campo codigo.
        $existente = ProductoExterno::query()
            ->when($identificadores !== [], function ($query) use ($identificadores, $marca): void {
                $query->where(function ($identityQuery) use ($identificadores): void {
                    foreach ($identificadores as $identificador) {
                        $identityQuery
                            ->orWhere('codigo', $identificador)
                            ->orWhere('modelo', $identificador);
                    }
                });

                if ($marca !== '') {
                    $query->where(function ($brandQuery) use ($marca): void {
                        $brandQuery
                            ->whereRaw('LOWER(marca) = ?', [mb_strtolower($marca)])
                            ->orWhereNull('marca')
                            ->orWhere('marca', '');
                    });
                }
            })
            ->when($identificadores === [], function ($query) use ($item, $marca): void {
                $query->where('descripcion', $item['descripcion'] ?? '')
                    ->where(function ($brandQuery) use ($marca): void {
                        if ($marca === '') {
                            $brandQuery->whereNull('marca')->orWhere('marca', '');
                        } else {
                            $brandQuery->whereRaw('LOWER(marca) = ?', [mb_strtolower($marca)]);
                        }
                    });
            })
            ->latest('id')
            ->first();

        if ($existente) {
            return (int) $existente->id;
        }

        $fingerprint = ProductoExterno::fingerprintFrom($item);

        $productoExterno = ProductoExterno::firstOrCreate(
            ['fingerprint' => $fingerprint],
            [
                'descripcion' => $item['descripcion'],
                'marca' => $item['marca'] ?? null,
                'modelo' => $item['modelo'] ?? null,
                'codigo' => $item['codigo'] ?? null,
                'unidad_medida' => $item['unidad_medida'] ?? 'UND',
                'proveedor' => $item['proveedor'] ?? null,
                'link_proveedor' => $item['link_proveedor'] ?? null,
                'costo_base_referencial' => $item['costo_base'] ?? 0,
                'moneda_id' => $item['moneda_id'] ?? null,
                'precio_incluye_igv' => $item['precio_incluye_igv'] ?? null,
                'plantilla_origen_id' => $item['plantilla_origen_id'] ?? null,
                'imagen' => $item['imagen'] ?? null,
                'garantia_meses' => $item['garantia_meses'] ?? null,
                'disponibilidad_tipo' => $item['disponibilidad_tipo'] ?? 'stock',
                'disponibilidad_dias' => $item['disponibilidad_dias'] ?? null,
                'stock' => $item['stock'] ?? 0,
                'activo' => true,
            ]
        );

        $contextUpdates = [];

        if (! $productoExterno->moneda_id && ! empty($item['moneda_id'])) {
            $contextUpdates['moneda_id'] = $item['moneda_id'];
        }

        if ($productoExterno->precio_incluye_igv === null && array_key_exists('precio_incluye_igv', $item)) {
            $contextUpdates['precio_incluye_igv'] = $item['precio_incluye_igv'];
        }

        if (! $productoExterno->plantilla_origen_id && ! empty($item['plantilla_origen_id'])) {
            $contextUpdates['plantilla_origen_id'] = $item['plantilla_origen_id'];
        }

        if ($contextUpdates !== []) {
            $productoExterno->forceFill($contextUpdates)->save();
        }

        return (int) $productoExterno->id;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function resolveCotizacionItemImagen(Request $request, int $index, array $item): ?string
    {
        $field = "items.$index.imagen";

        if (filter_var($item['imagen_eliminada'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        if ($request->hasFile($field)) {
            $request->validate([
                $field => 'image|max:2048',
            ]);

            return $request->file($field)->store('cotizacion-items', 'public');
        }

        foreach (['imagen', 'imagen_path'] as $key) {
            if (! empty($item[$key]) && is_string($item[$key])) {
                return $this->normalizePublicStoragePath($item[$key]);
            }
        }

        if (! empty($item['producto_id'])) {
            return Producto::whereKey($item['producto_id'])->value('imagen');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function resolveCotizacionItemImagenFromPayload(array $item): ?string
    {
        if (filter_var($item['imagen_eliminada'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        foreach (['imagen', 'imagen_path'] as $key) {
            if (! empty($item[$key]) && is_string($item[$key])) {
                return $this->normalizePublicStoragePath($item[$key]);
            }
        }

        if (! empty($item['producto_id'])) {
            return Producto::whereKey($item['producto_id'])->value('imagen');
        }

        return null;
    }

    private function normalizePublicStoragePath(string $path): ?string
    {
        $path = parse_url($path, PHP_URL_PATH) ?: $path;
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if (str_starts_with($path, 'storage/app/public/')) {
            $path = substr($path, strlen('storage/app/public/'));
        } elseif (str_starts_with($path, 'public/storage/')) {
            $path = substr($path, strlen('public/storage/'));
        } elseif (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if ($path === '' || str_contains($path, '../') || str_contains($path, '..\\')) {
            return null;
        }

        if (! preg_match('#^(productos|cotizacion-items)/[A-Za-z0-9._/-]+$#', $path)) {
            return null;
        }

        return $path;
    }

    private function todayBusinessDate(): string
    {
        return Carbon::today(self::BUSINESS_TIMEZONE)->toDateString();
    }

    private function ensureCanDelegateApproval(Request $request): void
    {
        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        abort(403, 'Solo superadmin puede delegar la aprobación.');
    }

    private function estadoCotizacionId(string $nombre): int
    {
        return (int) EstadoCotizacion::where('nombre', $nombre)->firstOrFail()->id;
    }

    private function reenviarSiEstabaRechazada(Request $request, Cotizacion $cotizacion, int $estadoAnteriorId): void
    {
        if ($estadoAnteriorId !== $this->estadoCotizacionId('rechazada')) {
            return;
        }

        $estadoEnviadaId = $this->estadoCotizacionId('enviada');

        $cotizacion->update([
            'estado_cotizacion_id' => $estadoEnviadaId,
        ]);

        if ($estadoAnteriorId === $estadoEnviadaId) {
            return;
        }

        if ($request->filled('comentario')) {
            CotizacionHistorial::create([
                'cotizacion_id' => $cotizacion->id,
                'estado_anterior_id' => $estadoAnteriorId,
                'estado_nuevo_id' => $estadoEnviadaId,
                'comentario' => $request->string('comentario')->toString(),
                'user_id' => $request->user()->id,
            ]);

            return;
        }

        CotizacionHistorial::create([
            'cotizacion_id' => $cotizacion->id,
            'estado_anterior_id' => $estadoAnteriorId,
            'estado_nuevo_id' => $estadoEnviadaId,
            'comentario' => 'Cotización editada luego de rechazo; enviada nuevamente a revisión.',
            'user_id' => $request->user()->id,
        ]);
    }

    private function ensureCanDelegateCotizacion(Request $request, Cotizacion $cotizacion): void
    {
        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        if ($this->isCotizacionOwnerOrEditDelegate($request, $cotizacion)) {
            return;
        }

        abort(403, 'No autorizado para delegar esta cotización.');
    }

    private function ensureCanEditCotizacion(Request $request, Cotizacion $cotizacion): void
    {
        $this->ensureCotizacionIsNotApprovedForDirectEdit($cotizacion);

        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        if ($this->isCotizacionOwnerOrEditDelegate($request, $cotizacion)) {
            return;
        }

        abort(403, 'No autorizado para editar esta cotización.');
    }

    private function ensureCotizacionWasNotUpdatedConcurrently(Request $request, Cotizacion $cotizacion): void
    {
        $lastKnownUpdatedAt = $request->input('last_known_updated_at');

        if (! is_string($lastKnownUpdatedAt) || trim($lastKnownUpdatedAt) === '' || ! $cotizacion->updated_at) {
            return;
        }

        $clientUpdatedAt = Carbon::parse($lastKnownUpdatedAt)->utc();
        $currentUpdatedAt = $cotizacion->updated_at->copy()->utc();

        if ($currentUpdatedAt->lessThanOrEqualTo($clientUpdatedAt)) {
            return;
        }

        abort(response()->json([
            'message' => 'Esta cotizacion fue modificada por otro usuario mientras la editabas. Recarga la cotizacion antes de guardar para no sobrescribir sus cambios.',
            'errors' => [
                'cotizacion' => [
                    'La version cargada en tu pantalla ya no es la mas reciente.',
                ],
            ],
        ], 409));
    }

    private function isCotizacionOwnerOrEditDelegate(Request $request, Cotizacion $cotizacion): bool
    {
        $userId = (int) $request->user()->id;

        return (int) $cotizacion->user_id === $userId
            || ($cotizacion->delegado_cotizacion_id && (int) $cotizacion->delegado_cotizacion_id === $userId);
    }

    private function shouldHideProfitability(Request $request): bool
    {
        return $request->user()?->hasAnyRole(['admin', 'contabilidad']) === true
            && ! $request->user()?->hasRole('superadmin');
    }

    private function hideCotizacionProfitability(Cotizacion $cotizacion): Cotizacion
    {
        $cotizacion->makeHidden(['ganancia', 'total_gasto']);

        if ($cotizacion->relationLoaded('items')) {
            $cotizacion->items->each(function ($item): void {
                $item->makeHidden(['ganancia', 'margen']);

                if ($item->relationLoaded('destinosEntrega')) {
                    $item->destinosEntrega->each(
                        fn ($destino) => $destino->makeHidden(['ganancia', 'margen'])
                    );
                }
            });
        }

        return $cotizacion;
    }

    private function hidePayloadProfitability(array $payload): array
    {
        unset($payload['ganancia'], $payload['total_gasto']);

        if (isset($payload['cotizacion']) && is_array($payload['cotizacion'])) {
            unset($payload['cotizacion']['ganancia'], $payload['cotizacion']['total_gasto']);
        }

        if (isset($payload['items']) && is_array($payload['items'])) {
            foreach ($payload['items'] as &$item) {
                if (is_array($item)) {
                    unset($item['ganancia'], $item['margen']);
                    if (isset($item['destinos_entrega']) && is_array($item['destinos_entrega'])) {
                        foreach ($item['destinos_entrega'] as &$destino) {
                            if (is_array($destino)) {
                                unset($destino['ganancia'], $destino['margen']);
                            }
                        }
                        unset($destino);
                    }
                }
            }
            unset($item);
        }

        return $payload;
    }

    private function ensureCanRequestModification(Request $request, Cotizacion $cotizacion): void
    {
        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        if ($this->isCotizacionOwnerOrEditDelegate($request, $cotizacion)) {
            return;
        }

        abort(403, 'No autorizado para solicitar modificacion de esta cotizacion.');
    }

    private function ensureCanViewModification(Request $request, CotizacionModificacion $modificacion): void
    {
        if ($request->user()->hasAnyRole(['superadmin', 'admin'])) {
            return;
        }

        $cotizacion = $modificacion->cotizacion;
        $userId = (int) $request->user()->id;

        if (
            (int) $modificacion->requested_by === $userId
            || (int) $cotizacion->user_id === $userId
            || ($cotizacion->delegado_cotizacion_id && (int) $cotizacion->delegado_cotizacion_id === $userId)
            || $this->isModificationProposalEditDelegate($modificacion, $userId)
        ) {
            return;
        }

        abort(403, 'No autorizado para ver esta modificacion.');
    }

    private function ensureCanEditModification(Request $request, CotizacionModificacion $modificacion): void
    {
        if (! in_array($modificacion->estado, [
            CotizacionModificacion::ESTADO_BORRADOR,
            CotizacionModificacion::ESTADO_EN_REVISION,
            CotizacionModificacion::ESTADO_RECHAZADA,
        ], true)) {
            abort(422, 'La modificacion ya fue aprobada y no puede editarse.');
        }

        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        if ((int) $modificacion->requested_by === (int) $request->user()->id) {
            return;
        }

        if ($this->isModificationProposalEditDelegate($modificacion, (int) $request->user()->id)) {
            return;
        }

        abort(403, 'No autorizado para editar esta modificacion.');
    }

    private function isModificationProposalEditDelegate(CotizacionModificacion $modificacion, int $userId): bool
    {
        $delegateId = data_get($modificacion->propuesta, 'delegado_cotizacion_id');

        return $delegateId !== null && (int) $delegateId === $userId;
    }

    private function ensureCanReviewModification(Request $request): void
    {
        if ($request->user()->hasAnyRole(['superadmin', 'admin'])) {
            return;
        }

        abort(403, 'No autorizado para revisar modificaciones de cotizacion.');
    }

    private function ensureCotizacionIsApproved(Cotizacion $cotizacion): void
    {
        $cotizacion->loadMissing('estadoCotizacion');

        if (strtolower((string) $cotizacion->estadoCotizacion?->nombre) === 'aprobada') {
            return;
        }

        abort(422, 'Solo las cotizaciones aprobadas pueden solicitar modificacion.');
    }

    private function ensureCotizacionIsNotApprovedForDirectEdit(Cotizacion $cotizacion): void
    {
        $cotizacion->loadMissing('estadoCotizacion');

        if (strtolower((string) $cotizacion->estadoCotizacion?->nombre) !== 'aprobada') {
            return;
        }

        abort(422, 'La cotizacion aprobada es de solo lectura. Solicita una modificacion para editarla.');
    }

    private function ensureCotizacionVersionSnapshot(Cotizacion $cotizacion, ?int $userId, ?string $notas = null): CotizacionVersion
    {
        $existing = $cotizacion->versiones()->where('version_number', 1)->first();

        if ($existing) {
            return $existing;
        }

        return CotizacionVersion::create([
            'cotizacion_id' => $cotizacion->id,
            'version_number' => 1,
            'numero_version' => $this->numeroVersion($cotizacion, 1),
            'snapshot' => $this->buildCotizacionSnapshot($cotizacion),
            'created_by' => $cotizacion->user_id,
            'approved_by' => $userId,
            'approved_at' => now(),
            'notas' => $notas,
        ]);
    }

    private function latestCotizacionVersion(Cotizacion $cotizacion): ?CotizacionVersion
    {
        return $cotizacion->versiones()
            ->lockForUpdate()
            ->reorder()
            ->orderByDesc('version_number')
            ->first();
    }

    private function numeroVersion(Cotizacion $cotizacion, int $versionNumber): string
    {
        return "{$cotizacion->numero} V{$versionNumber}";
    }

    // =========================
    // APROBAR COTIZACION
    // =========================
    private function authorizeApprovalOrRejection(Request $request, Cotizacion $cotizacion): void
    {
        if ($request->user()->hasRole('superadmin')) {
            return;
        }

        if (! $request->user()->hasRole('ventas')) {
            abort(403, 'No autorizado.');
        }

        if (! $cotizacion->delegado_id || $cotizacion->delegado_id != $request->user()->id) {
            abort(403, 'No autorizado. Debe ser el delegado asignado para aprobar o rechazar esta cotización.');
        }
    }

    public function aprobar(Request $request, Cotizacion $cotizacion)
    {
        $this->authorizeApprovalOrRejection($request, $cotizacion);

        // Buscar estado "aprobada" (generalmente es id 2 o 3)
        $estadoAprobada = EstadoCotizacion::where('nombre', 'aprobada')
            ->orWhere('nombre', 'Aprobada')
            ->first();

        if (! $estadoAprobada) {
            return response()->json([
                'message' => 'Estado "Aprobada" no encontrado en la base de datos',
            ], 404);
        }

        $estadoAnterior = $cotizacion->estado_cotizacion_id;

        DB::transaction(function () use ($request, $cotizacion, $estadoAprobada, $estadoAnterior) {
            $cotizacion->update([
                'fecha' => $this->todayBusinessDate(),
                'estado_cotizacion_id' => $estadoAprobada->id,
            ]);

            // Registrar en historial
            CotizacionHistorial::create([
                'cotizacion_id' => $cotizacion->id,
                'estado_anterior_id' => $estadoAnterior,
                'estado_nuevo_id' => $estadoAprobada->id,
                'comentario' => null,
                'user_id' => $request->user()->id,
            ]);

            $this->ensureCotizacionVersionSnapshot(
                $cotizacion->refresh(),
                $request->user()->id,
                'Version aprobada inicial.'
            );
        });

        $cotizacion->refresh()->load(['items.proveedores', 'items.destinosEntrega', 'costosAdicionales', 'cliente', 'estadoCotizacion', 'user', 'delegado']);

        if ($cotizacion->user) {
            $cotizacion->user->notify(new CotizacionAprobadaNotification($cotizacion, $request->user()));
        }

        $this->notifyLicitacionUsersIfLinked($cotizacion);

        return response()->json([
            'message' => 'Cotización aprobada correctamente',
            'cotizacion' => $cotizacion,
        ], 200);
    }

    // =========================
    // RECHAZAR COTIZACION
    // =========================
    public function rechazar(Request $request, Cotizacion $cotizacion)
    {
        $this->authorizeApprovalOrRejection($request, $cotizacion);

        $request->validate([
            'comentario_rechazo' => 'required|string|max:500',
        ]);

        // Buscar estado "rechazada"
        $estadoRechazada = EstadoCotizacion::where('nombre', 'rechazada')
            ->orWhere('nombre', 'Rechazada')
            ->first();

        if (! $estadoRechazada) {
            return response()->json([
                'message' => 'Estado "Rechazada" no encontrado en la base de datos',
            ], 404);
        }

        $estadoAnterior = $cotizacion->estado_cotizacion_id;

        DB::transaction(function () use ($request, $cotizacion, $estadoRechazada, $estadoAnterior) {
            $cotizacion->update([
                'estado_cotizacion_id' => $estadoRechazada->id,
            ]);

            // Registrar en historial
            CotizacionHistorial::create([
                'cotizacion_id' => $cotizacion->id,
                'estado_anterior_id' => $estadoAnterior,
                'estado_nuevo_id' => $estadoRechazada->id,
                'comentario' => $request->comentario_rechazo,
                'user_id' => $request->user()->id,
            ]);
        });

        $cotizacion->refresh()->load(['items.proveedores', 'items.destinosEntrega', 'costosAdicionales', 'cliente', 'estadoCotizacion', 'user', 'delegado', 'historial']);

        if ($cotizacion->user) {
            $cotizacion->user->notify(new CotizacionRechazadaNotification($cotizacion, $request->user(), $request->comentario_rechazo));
        }

        return response()->json([
            'message' => 'Cotización rechazada correctamente',
            'cotizacion' => $cotizacion,
        ], 200);
    }

    // SUBIR IMAGEN
    public function uploadImagen(Request $request)
    {
        $request->validate([
            'imagen' => 'required|image|max:2048',
        ]);

        $file = $request->file('imagen');
        $path = $file->store('cotizacion-items', 'public');

        activity('auditoria')
            ->causedBy($request->user())
            ->event('uploaded')
            ->withProperties([
                'attributes' => [
                    'tipo' => 'imagen_cotizacion_item',
                    'nombre_original' => $file->getClientOriginalName(),
                    'path' => $path,
                    'mime_type' => $file->getClientMimeType(),
                    'size' => $file->getSize(),
                ],
            ])
            ->log('Imagen de item de cotizacion subida');

        return response()->json([
            'path' => $path,
            'url' => asset('storage/'.$path),
        ]);
    }
}
