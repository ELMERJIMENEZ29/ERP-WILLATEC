<?php

namespace App\Console\Commands;

use App\Models\Cheque;
use App\Models\ChequeAlertaEnviada;
use App\Services\WorkflowNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class EnviarAlertasCheques extends Command
{
    protected $signature = 'cheques:enviar-alertas {--dry-run} {--today=}';

    protected $description = 'Genera alertas internas de cheques según los plazos contables configurados';

    public function handle(WorkflowNotificationService $notifications): int
    {
        $today = $this->option('today')
            ? Carbon::createFromFormat('Y-m-d', (string) $this->option('today'))->startOfDay()
            : Carbon::today('America/Lima');
        $sent = 0;
        $plazos = array_values(array_map('intval', array_filter(
            array_map('trim', explode(',', (string) config('contabilidad.cheques_dias'))),
            fn ($valor) => ctype_digit($valor) && (int) $valor <= 365
        )));
        if ($plazos === []) {
            return self::SUCCESS;
        }

        Cheque::query()
            ->with(['banco', 'proveedor', 'moneda', 'cuentasPorPagar.comprobante'])
            ->whereIn('estado', ['registrado', 'entregado'])
            ->whereHas('cuentasPorPagar.compra')
            ->whereDate('fecha_cheque', '>=', $today->toDateString())
            ->whereDate('fecha_cheque', '<=', $today->copy()->addDays(max($plazos))->toDateString())
            ->chunkById(100, function ($cheques) use ($today, $plazos, $notifications, &$sent): void {
                foreach ($cheques as $cheque) {
                    $vencimiento = Carbon::parse($cheque->fecha_cheque->toDateString(), $today->getTimezone())->startOfDay();
                    $days = (int) $today->diffInDays($vencimiento, false);
                    if (! in_array($days, $plazos, true)) {
                        continue;
                    }
                    $alreadySent = ChequeAlertaEnviada::query()
                        ->where('cheque_id', $cheque->id)
                        ->whereDate('fecha_vencimiento', $vencimiento->toDateString())
                        ->where('dias_antes', $days)
                        ->exists();
                    if ($alreadySent) {
                        continue;
                    }
                    if (! $this->option('dry-run')) {
                        $document = $cheque->cuentasPorPagar->first()?->comprobante;
                        $alerta = ChequeAlertaEnviada::firstOrCreate([
                            'cheque_id' => $cheque->id,
                            'fecha_vencimiento' => $vencimiento->toDateString(),
                            'dias_antes' => $days,
                        ], ['sent_at' => now()]);
                        if (! $alerta->wasRecentlyCreated) {
                            continue;
                        }
                        $mensaje = "El cheque {$cheque->numero} de {$cheque->banco?->nombre}, a favor de {$cheque->proveedor?->nombre}, por {$cheque->moneda?->codigo} {$cheque->monto}, vence el {$vencimiento->format('d/m/Y')}. Verifique la disponibilidad de fondos.".($document ? " Comprobante {$document->serie}-{$document->numero}." : '');
                        $notifications->contabilidad(
                            $days === 0 ? 'Cheque vence hoy' : "Cheque vence en {$days} días",
                            $mensaje,
                            '/contabilidad/cheques',
                            'cheque_por_vencer',
                            ['cheque_id' => $cheque->id, 'dias_restantes' => $days]
                        );
                        if (config('contabilidad.enviar_correos')) {
                            $this->enviarCorreos($cheque, $alerta, $mensaje);
                        }
                    }
                    $sent++;
                }
            });

        $this->info("Alertas de cheques: {$sent}");

        return self::SUCCESS;
    }

    private function enviarCorreos(Cheque $cheque, ChequeAlertaEnviada $alerta, string $texto): void
    {
        $destinatarios = array_unique(array_map('trim', explode(',', (string) config('contabilidad.cheques_destinatarios'))));
        $historial = [];
        foreach ($destinatarios as $correo) {
            if (! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $vigente = Cheque::query()->whereKey($cheque->id)->whereIn('estado', ['registrado', 'entregado'])
                ->whereDate('fecha_cheque', $alerta->fecha_vencimiento->toDateString())->exists();
            if (! $vigente) {
                break;
            }
            $evento = ['destinatario' => $correo, 'fecha' => now()->toIso8601String(), 'estado' => 'enviado'];
            try {
                Mail::raw($texto, fn ($mensaje) => $mensaje->to($correo)->subject("Vencimiento de cheque {$cheque->numero}"));
            } catch (\Throwable $error) {
                $evento['estado'] = 'fallido';
                $evento['error'] = class_basename($error);
            }
            $historial[] = $evento;
            $alerta->update(['historial_correo' => $historial]);
        }
    }
}
