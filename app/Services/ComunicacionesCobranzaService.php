<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class ComunicacionesCobranzaService
{
    public function configuracionLista(): bool
    {
        $config = config('mail.mailers.cobranza');
        if (app()->environment('testing') && ($config['transport'] ?? null) === 'array') {
            return true;
        }

        return ($config['transport'] ?? null) === 'smtp'
            && filled($config['host'] ?? null) && filled($config['username'] ?? null)
            && filled($config['password'] ?? null)
            && filter_var($config['from']['address'] ?? '', FILTER_VALIDATE_EMAIL);
    }

    public function enviarCorreo(array $datos, string $destinatario, string $asunto): void
    {
        if (! $this->configuracionLista()) {
            throw new \RuntimeException('Falta configurar el SMTP de cobranza.');
        }

        $enviado = Mail::mailer('cobranza')->send('emails.cobranza.mensaje', $datos, fn ($mensaje) => $mensaje
            ->to($destinatario)->subject($asunto));
        if (! $enviado) {
            throw new \RuntimeException('El transporte de cobranza omitió el envío.');
        }
    }

    public function procesar(int $id, bool $agradecimiento = false): void
    {
        if (! config('contabilidad.enviar_correos')) {
            return;
        }

        if (! $this->configuracionLista()) {
            logger()->warning('SMTP de cobranza incompleto. Envío omitido.');
            return;
        }

        $correo = DB::transaction(function () use ($id, $agradecimiento): ?array {
            $cuenta = CuentaPorCobrar::query()->with(['comprobante', 'moneda'])->lockForUpdate()->findOrFail($id);
            $hoy = now('America/Lima')->startOfDay();
            $evaluacion = $this->evaluar($cuenta, $agradecimiento, $hoy);
            if (! $evaluacion) {
                return null;
            }
            ['tipo' => $tipo, 'dias' => $dias, 'vencimiento' => $vencimiento] = $evaluacion;
            $clave = "{$id}:{$tipo}:".($agradecimiento ? 'liquidacion' : $hoy->toDateString());
            $documento = $cuenta->comprobante;
            $numero = "{$documento?->serie}-{$documento?->numero}";
            $asunto = $this->asunto($tipo, $numero);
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

            return [
                'clave' => $clave, 'asunto' => $asunto, 'destinatario' => $cuenta->correo_cobranza,
                'tipo' => $tipo, 'dias' => $dias, 'saldo' => (string) $cuenta->saldo, 'vencimiento' => $vencimiento,
            ];
        });

        if ($correo === null) {
            return;
        }
        $historial = DB::table('comunicaciones_cobranza')->where('clave', $correo['clave']);
        $actual = CuentaPorCobrar::find($id);
        $vigente = $actual ? $this->evaluar($actual, $agradecimiento, now('America/Lima')->startOfDay()) : null;
        if (! $vigente || $vigente['tipo'] !== $correo['tipo'] || $vigente['dias'] !== $correo['dias']
            || $this->asunto($vigente['tipo'], $actual->comprobante->serie.'-'.$actual->comprobante->numero) !== $correo['asunto']
            || $actual->correo_cobranza !== $correo['destinatario']
            || (string) $actual->saldo !== $correo['saldo']
            || $actual->fecha_vencimiento?->toDateString() !== $correo['vencimiento']) {
            $historial->update(['estado' => 'omitido', 'error' => 'La cuenta cambió antes del envío.', 'updated_at' => now()]);

            return;
        }
        try {
            $datos = $this->datosCorreo($actual, $correo['tipo'], $correo['dias']);
            $this->enviarCorreo($datos, $correo['destinatario'], $correo['asunto']);
        } catch (\Throwable $error) {
            // Una excepción del transporte no demuestra que el destinatario no recibió el mensaje.
            $historial->update(['estado' => 'incierto', 'error' => class_basename($error), 'updated_at' => now()]);
            return;
        }
        $historial->update(['estado' => 'enviado', 'updated_at' => now()]);
    }

    public function evaluar(CuentaPorCobrar $cuenta, bool $agradecimiento, \Carbon\CarbonInterface $hoy): ?array
    {
        if (! $cuenta->cobranza_automatica || $cuenta->entidad_estado || ! $cuenta->correo_cobranza
            || $cuenta->estado === CuentaPorCobrar::ESTADO_ANULADA) {
            return null;
        }
        $factura = $cuenta->comprobante;
        if (! $factura || $factura->tipo_operacion !== Comprobante::TIPO_OPERACION_VENTA || blank($factura->serie) || blank($factura->numero)
            || ! filter_var($cuenta->correo_cobranza, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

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

        return ['tipo' => $tipo, 'dias' => $dias, 'vencimiento' => $vencimiento];
    }

    public function asunto(string $tipo, string $numero): string
    {
        return match ($tipo) {
            'agradecimiento' => "Confirmación y agradecimiento de pago — Factura {$numero}",
            'mora' => "Recordatorio de factura vencida — {$numero}",
            default => "Recordatorio de vencimiento — Factura {$numero}",
        };
    }

    public function datosCorreo(CuentaPorCobrar $cuenta, string $tipo, ?int $dias): array
    {
        $cuenta->loadMissing(['comprobante', 'cliente', 'moneda']);
        $factura = $cuenta->comprobante;
        $moneda = $cuenta->moneda?->codigo ?: $cuenta->moneda?->simbolo;
        $pagos = [];
        $totales = [];
        if ($tipo === 'agradecimiento') {
            $movimientos = $cuenta->cobros()->with('moneda')->where('estado', \App\Models\Cobro::ESTADO_REGISTRADO)
                ->orderBy('fecha_cobro')->orderBy('id')->get();
            foreach ($movimientos as $cobro) {
                $codigo = $cobro->moneda?->codigo ?: $moneda;
                $pagos[] = [
                    'fecha' => $cobro->fecha_cobro?->format('d/m/Y'), 'moneda' => $codigo,
                    'monto' => $cobro->monto, 'referencia' => $cobro->referencia,
                ];
                $totales[$codigo] = ($totales[$codigo] ?? 0) + (int) round((float) $cobro->monto * 100);
            }
        }

        return [
            'tipo' => $tipo, 'dias' => $dias, 'cliente' => $cuenta->cliente?->nombre ?: $factura?->receptor_nombre,
            'numero' => trim($factura?->serie.'-'.$factura?->numero, '-'),
            'emision' => ($cuenta->fecha_emision ?? $factura?->fecha_emision)?->format('d/m/Y'),
            'vencimiento' => $cuenta->fecha_vencimiento?->format('d/m/Y'),
            'orden' => $tipo === 'agradecimiento' ? null : $cuenta->ocRecibida?->numero,
            'moneda' => $moneda, 'total' => $cuenta->total, 'saldo' => $cuenta->saldo,
            'porcentaje' => $factura?->detraccion_porcentaje,
            'detraccion' => $cuenta->detraccion_monto_original ?: $factura?->detraccion_monto_original,
            'pagos' => $pagos, 'totales' => array_map(fn ($centavos) => $centavos / 100, $totales),
        ];
    }

    public function detectarAbandonados(): int
    {
        return DB::table('comunicaciones_cobranza')->where('estado', 'pendiente')
            ->where('updated_at', '<', now()->subHour())
            ->update(['estado' => 'incierto', 'error' => 'Proceso interrumpido. Verifica la entrega antes de reintentar.', 'updated_at' => now()]);
    }
}
