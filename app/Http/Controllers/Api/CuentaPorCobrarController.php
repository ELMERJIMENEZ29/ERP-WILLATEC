<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCobroRequest;
use App\Http\Requests\StoreCuentaPorCobrarRequest;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Services\CuentaPorCobrarService;
use App\Services\WorkflowNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CuentaPorCobrarController extends Controller
{
    public function __construct(
        private readonly CuentaPorCobrarService $cuentaPorCobrarService,
        private readonly WorkflowNotificationService $notifications
    ) {}

    public function index(Request $request): JsonResponse
    {
        CuentaPorCobrar::query()
            ->whereIn('estado', [CuentaPorCobrar::ESTADO_PENDIENTE, CuentaPorCobrar::ESTADO_VENCIDA])
            ->where('monto_cobrado', 0)
            ->where('saldo', '>', 0)
            ->update(['estado' => CuentaPorCobrar::ESTADO_PENDIENTE]);

        CuentaPorCobrar::query()
            ->where('estado', CuentaPorCobrar::ESTADO_PENDIENTE)
            ->where('saldo', '>', 0)
            ->whereDate('fecha_vencimiento', '<', now()->toDateString())
            ->update(['estado' => CuentaPorCobrar::ESTADO_VENCIDA]);

        $query = CuentaPorCobrar::query()
            ->with([
                'comprobante',
                'ocRecibida',
                'cotizacion',
                'cliente',
                'moneda',
                'creadoPor',
            ])
            ->latest('id');

        $periodo = $request->validate(['anio' => ['nullable', 'integer', 'between:1900,9999'], 'mes' => ['nullable', 'integer', 'between:1,12']]);
        if (isset($periodo['anio'])) {
            $query->whereYear('fecha_emision', $periodo['anio']);
        }
        if (isset($periodo['mes'])) {
            $query->whereMonth('fecha_emision', $periodo['mes']);
        }

        if ($request->filled('estado')) {
            $query->where('estado', $request->string('estado'));
        }

        if ($request->filled('cliente_id')) {
            $query->where('cliente_id', $request->integer('cliente_id'));
        }

        if ($request->filled('oc_recibida_id')) {
            $query->where('oc_recibida_id', $request->integer('oc_recibida_id'));
        }

        if ($request->filled('buscar')) {
            $buscar = trim((string) $request->input('buscar'));

            $query->where(function ($query) use ($buscar): void {
                $query
                    ->whereHas('comprobante', function ($q) use ($buscar): void {
                        $q->where('serie', 'like', "%{$buscar}%")
                            ->orWhere('numero', 'like', "%{$buscar}%")
                            ->orWhere('receptor_nombre', 'like', "%{$buscar}%")
                            ->orWhere('receptor_ruc', 'like', "%{$buscar}%");
                    })
                    ->orWhereHas('cliente', function ($q) use ($buscar): void {
                        $q->where('nombre', 'like', "%{$buscar}%")
                            ->orWhere('ruc', 'like', "%{$buscar}%");
                    });
            });
        }

        return response()->json(
            $query->paginate(
                min(max((int) $request->input('per_page', 20), 1), 100)
            )
        );
    }

    public function storeDesdeComprobante(
        StoreCuentaPorCobrarRequest $request,
        Comprobante $comprobante
    ): JsonResponse {
        $existia = CuentaPorCobrar::query()->where('comprobante_id', $comprobante->id)->exists();
        $cuenta = $this->cuentaPorCobrarService->crearDesdeComprobante(
            $comprobante,
            $request->validated(),
            $request->user()?->id
        );
        if (! $existia) {
            $this->notifications->contabilidad('Cuenta por cobrar pendiente', "Se generó una CxC por {$cuenta->total}, con vencimiento {$cuenta->fecha_vencimiento?->format('d/m/Y')}.", '/contabilidad/cuentas-por-cobrar', 'cxc_creada', ['cuenta_por_cobrar_id' => $cuenta->id]);
        }

        return response()->json($cuenta, 201);
    }

    public function show(CuentaPorCobrar $cuentaPorCobrar): JsonResponse
    {
        $this->cuentaPorCobrarService->recalcular($cuentaPorCobrar);

        return response()->json(
            $cuentaPorCobrar->fresh(
                $this->cuentaPorCobrarService->relaciones()
            )
        );
    }

    public function ampliarVencimiento(Request $request, CuentaPorCobrar $cuentaPorCobrar): JsonResponse
    {
        $datos = $request->validate([
            'fecha_nueva' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'motivo' => ['required', 'string', 'max:500'],
            'cuota' => ['nullable', 'integer', 'min:1'],
        ]);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $cuentaPorCobrar, $datos) {
            $cuenta = CuentaPorCobrar::query()->lockForUpdate()->findOrFail($cuentaPorCobrar->id);
            abort_if($cuenta->estado === CuentaPorCobrar::ESTADO_ANULADA || $cuenta->saldo <= 0, 422, 'La cuenta ya no tiene saldo activo.');
            $anterior = $cuenta->fecha_vencimiento?->toDateString();
            $nueva = $datos['fecha_nueva'];
            $cronograma = $cuenta->cuotas_explicitas ?? [];
            if ($cronograma) {
                $pendientes = collect(\App\Services\CuotasFinancieras::detalle($cuenta))->where('saldo', '>', 0);
                $cuota = $pendientes->firstWhere('numero', $datos['cuota'] ?? null);
                abort_unless($cuota, 422, 'Selecciona una cuota pendiente.');
                $anterior = $cuota['vencimiento'];
                foreach ($cronograma as $indice => $fila) {
                    if ($fila['numero'] === $cuota['numero']) {
                        $cronograma[$indice]['vencimiento'] = $nueva;
                    }
                }
                $cuenta->cuotas_explicitas = $cronograma;
                $cuenta->fecha_vencimiento = $pendientes->map(fn ($fila) => $fila['numero'] === $cuota['numero'] ? $nueva : $fila['vencimiento'])->max();
            } else {
                abort_if(isset($datos['cuota']), 422, 'La cuenta no tiene cuotas.');
                $cuenta->fecha_vencimiento = $nueva;
            }
            abort_if($anterior && $nueva <= $anterior, 422, 'La nueva fecha debe ser posterior al vencimiento actual.');
            $cuenta->save();
            $this->cuentaPorCobrarService->recalcular($cuenta);
            activity()->performedOn($cuenta)->causedBy($request->user())
                ->withProperties([...$datos, 'fecha_anterior' => $anterior])->log('cxc_vencimiento_ampliado');

            return response()->json($cuenta->fresh());
        });
    }

    public function registrarCobro(
        StoreCobroRequest $request,
        CuentaPorCobrar $cuentaPorCobrar
    ): JsonResponse {
        $cobrosAntes = $cuentaPorCobrar->cobros()->count();
        $cuenta = $this->cuentaPorCobrarService->registrarCobro(
            $cuentaPorCobrar,
            $request->validated(),
            $request->user()?->id
        );
        if ($cuenta->cobros()->count() > $cobrosAntes) {
            if ($cuenta->estado === CuentaPorCobrar::ESTADO_COBRADA) {
                app(\App\Services\ComunicacionesCobranzaService::class)->procesar($cuenta->id, true);
            }
            $this->notifications->contabilidad('Cobro registrado', "Se registró un cobro de {$request->validated('monto')} en la CxC #{$cuenta->id}. Saldo: {$cuenta->saldo}.", '/contabilidad/cuentas-por-cobrar', 'cobro_registrado', ['cuenta_por_cobrar_id' => $cuenta->id]);
        }

        return response()->json($cuenta, 201);
    }

    public function configurarCobranza(Request $request, CuentaPorCobrar $cuentaPorCobrar): JsonResponse
    {
        $datos = $request->validate([
            'entidad_estado' => ['required', 'boolean'],
            'cobranza_automatica' => ['required', 'boolean'],
            'correo_cobranza' => ['nullable', 'email', 'max:255', 'required_if:cobranza_automatica,true'],
        ]);
        if ($datos['entidad_estado']) {
            $datos['cobranza_automatica'] = false;
            $datos['correo_cobranza'] = null;
        }
        $cuentaPorCobrar->update($datos);

        return response()->json($cuentaPorCobrar);
    }

    public function comunicaciones(CuentaPorCobrar $cuentaPorCobrar): JsonResponse
    {
        return response()->json(\Illuminate\Support\Facades\DB::table('comunicaciones_cobranza')
            ->where('cuenta_por_cobrar_id', $cuentaPorCobrar->id)->latest('id')->paginate(20));
    }

    public function conciliarComunicacion(Request $request, CuentaPorCobrar $cuentaPorCobrar, int $comunicacion): JsonResponse
    {
        abort_unless($request->user()->hasRole(['admin', 'superadmin']), 403);
        $datos = $request->validate(['resultado' => ['required', 'in:enviado,fallido'], 'motivo' => ['required', 'string', 'max:255']]);
        \Illuminate\Support\Facades\DB::transaction(function () use ($cuentaPorCobrar, $comunicacion, $datos, $request): void {
            $consulta = \Illuminate\Support\Facades\DB::table('comunicaciones_cobranza')->where('cuenta_por_cobrar_id', $cuentaPorCobrar->id)
                ->where('id', $comunicacion)->where('estado', 'incierto');
            abort_unless($consulta->update(['estado' => $datos['resultado'], 'error' => $datos['motivo'], 'updated_at' => now()]) === 1, 409);
            activity()->performedOn($cuentaPorCobrar)->causedBy($request->user())->withProperties([
                'comunicacion_id' => $comunicacion, ...$datos,
            ])->log('comunicacion_cobranza_conciliada');
        });

        return response()->json(['estado' => $datos['resultado']]);
    }

    public function anularCobro(Cobro $cobro): JsonResponse
    {
        return response()->json(
            $this->cuentaPorCobrarService->anularCobro($cobro)
        );
    }

    public function anular(CuentaPorCobrar $cuentaPorCobrar): JsonResponse
    {
        return response()->json(
            $this->cuentaPorCobrarService->anularCuenta($cuentaPorCobrar)
        );
    }

    public function actualizarSeguimiento(Request $request, CuentaPorCobrar $cuentaPorCobrar): JsonResponse
    {
        $data = $request->validate([
            'estado_operativo' => ['nullable', 'in:por_validar_factura,registrado,observado,aceptado_para_pago,vencido,cancelado'],
            'fecha_estimada_pago' => ['nullable', 'date'],
            'detraccion_monto_programado' => ['nullable', 'numeric', 'min:0'],
            'detraccion_fecha_programada' => ['nullable', 'date'],
            'detraccion_fecha_pago' => ['nullable', 'date'],
        ]);
        $cuentaPorCobrar->update($data);

        return response()->json($cuentaPorCobrar->fresh($this->cuentaPorCobrarService->relaciones()));
    }
}
