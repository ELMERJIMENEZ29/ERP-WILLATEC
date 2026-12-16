<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\User;
use App\Services\WorkflowNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransferenciaComprobanteController extends Controller
{
    private const TABLA = 'transferencias_comprobantes';
    private const URL = '/contabilidad/comprobantes';

    public function index(Request $request, Comprobante $comprobante)
    {
        return response()->json(DB::table(self::TABLA)->where('comprobante_id', $comprobante->id)->latest('id')->get());
    }

    public function store(Request $request, Comprobante $comprobante, WorkflowNotificationService $notificaciones)
    {
        $usuario = $request->user();
        abort_unless($usuario->hasRole('contabilidad'), 403);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:2000']]);

        $id = DB::transaction(function () use ($usuario, $comprobante, $datos, $notificaciones) {
            $actual = Comprobante::query()->lockForUpdate()->findOrFail($comprobante->id);
            $this->validarComprobante($actual);
            $pendiente = DB::table(self::TABLA)->where('comprobante_id', $actual->id)->where('estado', 'pendiente')->first();
            if ($pendiente) {
                if ((int) $pendiente->solicitante_id === (int) $usuario->id && $pendiente->motivo === $datos['motivo']) {
                    return $pendiente->id;
                }
                throw ValidationException::withMessages(['motivo' => 'Ya existe una solicitud pendiente.']);
            }
            $id = DB::table(self::TABLA)->insertGetId([
                'comprobante_id' => $actual->id, 'solicitante_id' => $usuario->id,
                'origen' => $actual->tipo_operacion, 'destino' => $actual->tipo_operacion === 'compra' ? 'gasto' : 'compra',
                'motivo' => $datos['motivo'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            activity()->performedOn($actual)->causedBy($usuario)->withProperties(['solicitud_id' => $id])->log('transferencia_solicitada');
            User::role(['superadmin', 'admin'])->get()
                ->filter(fn (User $revisor) => $revisor->hasRole('superadmin') || $revisor->can('contabilidad.comprobantes.transferencias.aprobar'))
                ->each(fn (User $revisor) => $notificaciones->usuario($revisor->id, 'Transferencia pendiente',
                    "Revisa la solicitud del comprobante {$actual->serie}-{$actual->numero}.", self::URL, 'transferencia_pendiente'));

            return $id;
        });

        return response()->json(DB::table(self::TABLA)->find($id), 201);
    }

    public function resolver(Request $request, Comprobante $comprobante, int $solicitud, WorkflowNotificationService $notificaciones)
    {
        $usuario = $request->user();
        abort_unless($usuario->hasRole('superadmin') || ($usuario->hasRole('admin') && $usuario->can('contabilidad.comprobantes.transferencias.aprobar')), 403);
        $datos = $request->validate(['estado' => ['required', 'in:aprobada,rechazada'], 'motivo' => ['nullable', 'string', 'max:2000']]);
        $fila = DB::transaction(function () use ($usuario, $comprobante, $solicitud, $datos, $notificaciones) {
            $actual = Comprobante::query()->lockForUpdate()->findOrFail($comprobante->id);
            $consulta = DB::table(self::TABLA)->where('comprobante_id', $actual->id)->where('id', $solicitud);
            $fila = $consulta->first();
            abort_unless($fila, 404);
            if ($fila->estado === $datos['estado']) {
                return $fila;
            }
            if ($fila->estado !== 'pendiente') {
                throw ValidationException::withMessages(['estado' => 'La solicitud ya fue resuelta.']);
            }
            if ($datos['estado'] === 'aprobada') {
                $this->validarComprobante($actual);
                if ($actual->tipo_operacion !== $fila->origen) {
                    throw ValidationException::withMessages(['estado' => 'La clasificación del comprobante cambió.']);
                }
                $actual->update(['tipo_operacion' => $fila->destino]);
            }
            $consulta->update([
                'estado' => $datos['estado'], 'revisor_id' => $usuario->id, 'motivo_revision' => $datos['motivo'] ?? null,
                'revisado_en' => now(), 'updated_at' => now(),
            ]);
            activity()->performedOn($actual)->causedBy($usuario)->withProperties([
                'solicitud_id' => $solicitud, 'origen' => $fila->origen, 'destino' => $fila->destino,
                'resultado' => $datos['estado'],
            ])->log('transferencia_resuelta');
            $notificaciones->usuario($fila->solicitante_id, 'Transferencia resuelta', "Solicitud {$datos['estado']} para {$actual->serie}-{$actual->numero}.", self::URL, 'transferencia_resuelta');

            return $consulta->first();
        });

        return response()->json($fila);
    }

    private function validarComprobante(Comprobante $comprobante): void
    {
        if (! in_array($comprobante->tipo_operacion, ['compra', 'gasto'], true) || $comprobante->estado === Comprobante::ESTADO_ANULADO) {
            throw ValidationException::withMessages(['comprobante' => 'Solo se pueden transferir compras y gastos vigentes.']);
        }
    }
}
