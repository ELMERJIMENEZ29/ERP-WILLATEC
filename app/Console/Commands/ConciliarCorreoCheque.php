<?php

namespace App\Console\Commands;

use App\Models\ChequeAlertaEnviada;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ConciliarCorreoCheque extends Command
{
    protected $signature = 'cheques:conciliar-correo {alerta} {destinatario} {resultado : enviado o fallido_confirmado} {motivo}';

    protected $description = 'Registra el resultado verificado de un intento de correo incierto de cheque';

    public function handle(): int
    {
        $resultado = (string) $this->argument('resultado');
        $motivo = trim((string) $this->argument('motivo'));
        if ($motivo === '' || ! in_array($resultado, ['enviado', 'fallido_confirmado'], true)) {
            $this->error('Indica un resultado verificado y un motivo.');

            return self::FAILURE;
        }

        $actualizado = DB::transaction(function () use ($resultado, $motivo): bool {
            $alerta = ChequeAlertaEnviada::query()->lockForUpdate()->find($this->argument('alerta'));
            $historial = $alerta?->historial_correo ?? [];
            $indice = array_search($this->argument('destinatario'), array_column($historial, 'destinatario'), true);
            if ($indice === false || ! in_array($historial[$indice]['estado'], ['incierto', 'fallido'], true)) {
                return false;
            }

            $historial[$indice]['estado'] = $resultado;
            $historial[$indice]['conciliaciones'][] = [
                'fecha' => now()->toIso8601String(), 'resultado' => $resultado, 'motivo' => $motivo,
            ];
            $alerta->update(['historial_correo' => $historial]);

            return true;
        });

        if (! $actualizado) {
            $this->error('No se encontró un intento incierto para ese destinatario.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
