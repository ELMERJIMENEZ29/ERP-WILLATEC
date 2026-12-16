<?php

namespace App\Services;

use App\Models\CuentaPorCobrar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class ComunicacionesCobranzaService
{
    public function procesar(int $id, bool $agradecimiento = false): void
    {
        if (! config('contabilidad.enviar_correos')) {
            return;
        }

        $correo = DB::transaction(function () use ($id, $agradecimiento): ?array {
            $cuenta = CuentaPorCobrar::query()->with(['comprobante', 'moneda'])->lockForUpdate()->findOrFail($id);
            if (! $cuenta->cobranza_automatica || $cuenta->entidad_estado || ! $cuenta->correo_cobranza
                || $cuenta->estado === CuentaPorCobrar::ESTADO_ANULADA) {
                return null;
            }
            $hoy = now('America/Lima')->startOfDay();
            $vencimiento = $cuenta->fecha_vencimiento?->toDateString();
            $dias = $vencimiento ? (int) $hoy->diffInDays($hoy->copy()->setDateFrom($cuenta->fecha_vencimiento), false) : null;
            if ($agradecimiento) {
                if ($cuenta->estado !== CuentaPorCobrar::ESTADO_COBRADA || (float) $cuenta->saldo > 0) {
                    return null;
                }
            } elseif ((float) $cuenta->saldo <= 0 || $dias === null || $dias > 10) {
                return null;
            }

            $tipo = $agradecimiento ? 'agradecimiento' : ($dias < 0 ? 'mora' : 'vencimiento');
            $clave = "{$id}:{$tipo}:".($agradecimiento ? 'liquidacion' : $hoy->toDateString());
            $documento = $cuenta->comprobante;
            $numero = "{$documento?->serie}-{$documento?->numero}";
            $asunto = match ($tipo) {
                'agradecimiento' => "Confirmación y agradecimiento de pago — Factura {$numero}",
                'mora' => "Recordatorio de factura vencida — {$numero}",
                default => "Recordatorio de vencimiento — Factura {$numero}",
            };
            $creado = DB::table('comunicaciones_cobranza')->insertOrIgnore([
                'cuenta_por_cobrar_id' => $id, 'clave' => $clave, 'tipo' => $tipo, 'destinatario' => $cuenta->correo_cobranza,
                'asunto' => $asunto, 'estado' => 'pendiente', 'intentos' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $creado) {
                $reclamado = DB::table('comunicaciones_cobranza')->where('clave', $clave)
                    ->where('estado', 'fallido')->where('intentos', '<', 3)
                    ->update([
                        'estado' => 'pendiente', 'intentos' => DB::raw('intentos + 1'),
                        'destinatario' => $cuenta->correo_cobranza, 'error' => null, 'updated_at' => now(),
                    ]);
                if (! $reclamado) {
                    return null;
                }
            }

            $mensaje = $agradecimiento
                ? "Gracias por completar el pago de la factura {$numero}."
                : "Factura {$numero}. Vencimiento {$vencimiento}. Saldo pendiente {$cuenta->moneda?->codigo} {$cuenta->saldo}. "
                    .($dias < 0 ? 'Días de atraso: '.abs($dias) : "Días restantes: {$dias}");

            return [
                'clave' => $clave, 'asunto' => $asunto, 'destinatario' => $cuenta->correo_cobranza,
                'mensaje' => $mensaje, 'saldo' => (string) $cuenta->saldo, 'vencimiento' => $vencimiento,
            ];
        });

        if ($correo === null) {
            return;
        }
        $historial = DB::table('comunicaciones_cobranza')->where('clave', $correo['clave']);
        $actual = CuentaPorCobrar::find($id);
        if (! $actual || $actual->entidad_estado || ! $actual->cobranza_automatica
            || $actual->estado === CuentaPorCobrar::ESTADO_ANULADA
            || $actual->correo_cobranza !== $correo['destinatario']
            || (string) $actual->saldo !== $correo['saldo']
            || $actual->fecha_vencimiento?->toDateString() !== $correo['vencimiento']) {
            $historial->update(['estado' => 'omitido', 'error' => 'La cuenta cambió antes del envío.', 'updated_at' => now()]);

            return;
        }
        try {
            Mail::raw($correo['mensaje'], fn ($mensaje) => $mensaje->to($correo['destinatario'])->subject($correo['asunto']));
        } catch (\Throwable $error) {
            // Una excepción del transporte no demuestra que el destinatario no recibió el mensaje.
            $historial->update(['estado' => 'incierto', 'error' => class_basename($error), 'updated_at' => now()]);
            return;
        }
        $historial->update(['estado' => 'enviado', 'updated_at' => now()]);
    }

    public function detectarAbandonados(): int
    {
        return DB::table('comunicaciones_cobranza')->where('estado', 'pendiente')
            ->where('updated_at', '<', now()->subHour())
            ->update(['estado' => 'incierto', 'error' => 'Proceso interrumpido. Verifica la entrega antes de reintentar.', 'updated_at' => now()]);
    }
}
