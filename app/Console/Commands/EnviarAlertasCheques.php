<?php

namespace App\Console\Commands;

use App\Models\Cheque;
use App\Models\ChequeAlertaEnviada;
use App\Services\WorkflowNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class EnviarAlertasCheques extends Command
{
    protected $signature = 'cheques:enviar-alertas {--dry-run} {--today=}';

    protected $description = 'Genera alertas internas de cheques según los plazos contables configurados';

    private array $direcciones = [];

    private bool $falloEnvio = false;

    public function handle(WorkflowNotificationService $notifications): int
    {
        $this->falloEnvio = false;
        $this->direcciones = [];
        foreach (['para' => 'cheques_destinatarios', 'cc' => 'cheques_cc'] as $tipo => $clave) {
            foreach (explode(',', (string) config("contabilidad.{$clave}")) as $valor) {
                $correo = strtolower(trim($valor));
                if ($correo === '') {
                    continue;
                }
                if (! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                    $this->error("Dirección inválida en {$clave}. Revisa la configuración de cheques.");
                    $this->falloEnvio = true;
                    continue;
                }
                $this->direcciones[$correo] ??= $tipo;
            }
        }
        if ($this->option('dry-run')) {
            $this->line('Simulación sin envíos. Remitente: '.config('mail.from.address'));
            $this->line('Envíos de cheques: '.(config('contabilidad.cheques_enviar_correos') ? 'habilitados' : 'deshabilitados'));
            foreach (['para' => 'Para', 'cc' => 'CC'] as $tipo => $etiqueta) {
                $this->line($etiqueta.': '.implode(', ', array_keys($this->direcciones, $tipo, true)));
            }
        }
        if (! in_array('para', $this->direcciones, true) && config('contabilidad.cheques_enviar_correos')) {
            $this->error('Faltan destinatarios principales de cheques.');
            $this->falloEnvio = true;
        }
        if ($this->falloEnvio) {
            $this->direcciones = [];
        }
        $today = $this->option('today')
            ? Carbon::createFromFormat('Y-m-d', (string) $this->option('today'))->startOfDay()
            : Carbon::today('America/Lima');
        if (! $this->option('dry-run')) {
            $this->detectarIntentosAbandonados();
        }
        if (! $this->option('dry-run') && config('contabilidad.cheques_enviar_correos')) {
            $this->reintentarFallosConfirmados($today);
        }
        $sent = 0;
        $plazos = array_values(array_map('intval', array_filter(
            array_map('trim', explode(',', (string) config('contabilidad.cheques_dias'))),
            fn ($valor) => ctype_digit($valor) && (int) $valor <= 365
        )));
        if ($plazos === []) {
            $this->error('Configura al menos un plazo de alerta entre 0 y 365 días.');
            return self::FAILURE;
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
                    if ($alreadySent && ($this->option('dry-run') || ! config('contabilidad.cheques_enviar_correos'))) {
                        continue;
                    }
                    if (! $this->option('dry-run')) {
                        $document = $cheque->cuentasPorPagar->first()?->comprobante;
                        $alerta = ChequeAlertaEnviada::firstOrCreate([
                            'cheque_id' => $cheque->id,
                            'fecha_vencimiento' => $vencimiento->toDateString(),
                            'dias_antes' => $days,
                        ], ['sent_at' => now()]);
                        $mensaje = "El cheque {$cheque->numero} de {$cheque->banco?->nombre}, a favor de {$cheque->proveedor?->nombre}, por {$cheque->moneda?->codigo} {$cheque->monto}, vence el {$vencimiento->format('d/m/Y')}. Verifique la disponibilidad de fondos.".($document ? " Comprobante {$document->serie}-{$document->numero}." : '');
                        if ($alerta->wasRecentlyCreated) {
                            $notifications->contabilidad(
                                $days === 0 ? 'Cheque vence hoy' : "Cheque vence en {$days} días",
                                $mensaje,
                                '/contabilidad/cheques',
                                'cheque_por_vencer',
                                ['cheque_id' => $cheque->id, 'dias_restantes' => $days]
                            );
                        }
                        if (config('contabilidad.cheques_enviar_correos')) {
                            $this->enviarCorreos($cheque, $alerta, $mensaje);
                        }
                    }
                    $sent++;
                }
            });

        $this->info("Alertas de cheques: {$sent}");

        return $this->falloEnvio ? self::FAILURE : self::SUCCESS;
    }

    private function enviarCorreos(Cheque $cheque, ChequeAlertaEnviada $alerta, string $texto, bool $soloReintentos = false): void
    {
        if (! $this->direcciones || ! $this->chequeVigente($cheque, $alerta)) {
            return;
        }

        // Reclamar el conjunto bajo un mismo bloqueo evita duplicar copias en ejecuciones concurrentes.
        $grupo = DB::transaction(function () use ($alerta, $soloReintentos): array {
            $fila = ChequeAlertaEnviada::query()->lockForUpdate()->findOrFail($alerta->id);
            $historial = $fila->historial_correo ?? [];
            $grupo = ['para' => [], 'cc' => []];
            foreach ($this->direcciones as $correo => $tipo) {
                $indice = array_search($correo, array_column($historial, 'destinatario'), true);
                $previo = $indice === false ? null : $historial[$indice];
                if ($soloReintentos && ! $previo) {
                    continue;
                }
                if ($previo && ($previo['estado'] !== 'fallido_confirmado' || ($previo['intentos'] ?? 1) >= 3)) {
                    continue;
                }
                $grupo[$tipo][] = $correo;
                $historial[$indice === false ? count($historial) : $indice] = [
                    'destinatario' => $correo, 'tipo_destinatario' => $tipo,
                    'fecha' => now()->toIso8601String(), 'estado' => 'procesando',
                    'intentos' => ($previo['intentos'] ?? 0) + 1,
                    'conciliaciones' => $previo['conciliaciones'] ?? [],
                    'resultados_anteriores' => $previo ? [
                        ...($previo['resultados_anteriores'] ?? []),
                        array_intersect_key($previo, array_flip(['fecha', 'estado', 'error'])),
                    ] : [],
                ];
            }
            if ($grupo['para'] || $grupo['cc']) {
                $fila->update(['historial_correo' => $historial]);
            }

            return $grupo;
        });

        $destinos = array_merge($grupo['para'], $grupo['cc']);
        if (! $destinos) {
            return;
        }
        $estado = 'omitido';
        $error = null;
        if ($this->chequeVigente($cheque, $alerta)) {
            try {
                $enviado = Mail::raw($texto, function ($mensaje) use ($grupo, $cheque) {
                    $mensaje->subject("Vencimiento de cheque {$cheque->numero}");
                    // Un reintento puede tener solo la copia pendiente.
                    $mensaje->to($grupo['para'] ?: $grupo['cc']);
                    if ($grupo['para'] && $grupo['cc']) {
                        $mensaje->cc($grupo['cc']);
                    }
                });
                $estado = $enviado === null ? 'omitido' : 'enviado';
            } catch (\Throwable $fallo) {
                $estado = 'incierto';
                $error = class_basename($fallo);
                $this->error("Entrega incierta de alerta #{$alerta->id}. Revisa el transporte antes de reintentar.");
                $this->falloEnvio = true;
            }
        }
        DB::transaction(function () use ($alerta, $destinos, $estado, $error): void {
            $fila = ChequeAlertaEnviada::query()->lockForUpdate()->findOrFail($alerta->id);
            $historial = $fila->historial_correo;
            foreach ($historial as $indice => $entrada) {
                if (in_array($entrada['destinatario'], $destinos, true) && $entrada['estado'] === 'procesando') {
                    $historial[$indice] = [...$entrada, 'estado' => $estado, 'error' => $error];
                }
            }
            $fila->update(['historial_correo' => $historial]);
        });
    }

    private function reintentarFallosConfirmados(Carbon $today): void
    {
        ChequeAlertaEnviada::query()->whereNotNull('historial_correo')
            ->whereDate('fecha_vencimiento', '>=', $today->toDateString())
            ->eachById(function (ChequeAlertaEnviada $alerta) use ($today): void {
                $fechaOriginal = $alerta->fecha_vencimiento->copy()->subDays($alerta->dias_antes);
                if ($fechaOriginal->toDateString() >= $today->toDateString()
                    || ! in_array('fallido_confirmado', array_column($alerta->historial_correo, 'estado'), true)) {
                    return;
                }

                $cheque = Cheque::query()->with(['moneda', 'proveedor', 'banco'])
                    ->whereHas('cuentasPorPagar.compra')->find($alerta->cheque_id);
                if (! $cheque) {
                    return;
                }

                $fecha = $alerta->fecha_vencimiento->format('d/m/Y');
                $texto = "El cheque {$cheque->numero} de {$cheque->banco?->nombre}, a favor de {$cheque->proveedor?->nombre}, por {$cheque->moneda?->codigo} {$cheque->monto}, vence el {$fecha}.";
                $this->enviarCorreos($cheque, $alerta, $texto, soloReintentos: true);
            });
    }

    private function detectarIntentosAbandonados(): void
    {
        ChequeAlertaEnviada::query()
            ->whereNotNull('historial_correo')
            ->eachById(function (ChequeAlertaEnviada $alerta): void {
                if (! in_array('procesando', array_column($alerta->historial_correo, 'estado'), true)) {
                    return;
                }
                DB::transaction(function () use ($alerta): void {
                    $fila = ChequeAlertaEnviada::query()->lockForUpdate()->findOrFail($alerta->id);
                    $historial = $fila->historial_correo;
                    foreach ($historial as $indice => $intento) {
                        if ($intento['estado'] === 'procesando' && Carbon::parse($intento['fecha'])->lt(now()->subHour())) {
                            $historial[$indice]['estado'] = 'incierto';
                            $historial[$indice]['error'] = 'Intento interrumpido. Requiere conciliación.';
                        }
                    }
                    if ($historial !== $fila->historial_correo) {
                        $fila->update(['historial_correo' => $historial]);
                    }
                });
            });
    }

    private function chequeVigente(Cheque $cheque, ChequeAlertaEnviada $alerta): bool
    {
        return (bool) config('contabilidad.cheques_enviar_correos')
            && Cheque::query()->whereKey($cheque->id)->whereIn('estado', ['registrado', 'entregado'])
                ->whereDate('fecha_cheque', $alerta->fecha_vencimiento->toDateString())->exists();
    }
}
