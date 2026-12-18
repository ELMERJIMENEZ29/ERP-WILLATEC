<?php

// COMANDO PARA ENVIAR ALERTAS DE VENCIMIENTO DE OPORTUNIDADES A LOS USUARIOS ACTIVOS

namespace App\Console\Commands;

use App\Models\Licitacion;
use App\Models\User;
use App\Notifications\OportunidadVencimientoNotification;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class EnviarAlertasOportunidades extends Command
{
    // SE DEFINE EL NOMBRE DEL COMANDO Y SUS OPCIONES
    protected $signature = 'oportunidades:enviar-alertas {--dry-run : Simula el proceso sin crear notificaciones}';

    protected $description = 'Envia notificaciones automaticas por oportunidades proximas a vencer o vencidas';

    // SE DEFINE UNA CONSTANTE PARA LOS ESTADOS DE OPORTUNIDADES QUE SERÁN SEGUIMIENTO PARA ENVIAR ALERTAS
    private const TRACKED_STATES = ['sin_atender', 'en_atencion', 'cotizacion_generada', 'vencida'];

    // SE DEFINE UNA CONSTANTE PARA LOS RECORDATORIOS DE ALERTAS CON SUS RESPECTIVOS TIEMPOS EN MINUTOS Y ETIQUETAS
    private const REMINDERS = [
        ['key' => '10m', 'minutes' => 10, 'label' => '10 minutos'],
        ['key' => '1h', 'minutes' => 60, 'label' => '1 hora'],
        ['key' => '24h', 'minutes' => 1440, 'label' => '24 horas'],
    ];

    // SE DEFINE EL MÉTODO PRINCIPAL QUE SE EJECUTA CUANDO SE LLAMA AL COMANDO
    public function handle(): int
    {
        // SE OBTIENE LA FECHA Y HORA ACTUAL EN LA ZONA HORARIA DE LIMA
        $now = Carbon::now('America/Lima');
        // SE OBTIENE EL VALOR DE LA OPCIÓN "dry-run" PARA DETERMINAR SI SE SIMULA EL PROCESO SIN CREAR NOTIFICACIONES
        $dryRun = (bool) $this->option('dry-run');
        // SE OBTIENE LA LISTA DE USUARIOS ACTIVOS QUE RECIBIRÁN LAS NOTIFICACIONES
        $users = User::query()->where('activo', true)->get();
        // SE INICIALIZAN CONTADORES PARA LAS OPORTUNIDADES ENVIADAS Y OMITIDAS
        $sent = 0;
        $skipped = 0;

        // SE VERIFICA SI HAY USUARIOS ACTIVOS PARA NOTIFICAR; SI NO HAY, SE MUESTRA UNA ADVERTENCIA Y SE TERMINA EL COMANDO
        if ($users->isEmpty()) {
            $this->warn('No hay usuarios activos para notificar.');

            return self::SUCCESS;
        }

        // SE CONSULTAN LAS OPORTUNIDADES QUE ESTÁN EN LOS ESTADOS SEGUIMIENTO Y CUYA VIGENCIA ESTÁ DENTRO DEL RANGO DE 1 DÍA A PARTIR DE LA FECHA Y HORA ACTUAL
        Licitacion::query()
            // SE FILTRAN LAS OPORTUNIDADES POR ESTADO, VIGENCIA Y SE ORDENAN POR FECHA DE VIGENCIA
            ->whereIn('estado', self::TRACKED_STATES)
            ->whereNotNull('vigencia')
            // SE FILTRAN LAS OPORTUNIDADES CUYA VIGENCIA ES MENOR O IGUAL A 1 DÍA A PARTIR DE LA FECHA Y HORA ACTUAL
            ->where('vigencia', '<=', $now->copy()->addDay())
            ->orderBy('vigencia')
            // SE PROCESAN LAS OPORTUNIDADES EN BLOQUES DE 100 PARA EVITAR CARGA EXCESIVA
            ->chunkById(100, function ($oportunidades) use ($now, $dryRun, $users, &$sent, &$skipped): void {
                // SE ITERA SOBRE CADA OPORTUNIDAD PARA DETERMINAR SI SE DEBE ENVIAR UNA ALERTA
                foreach ($oportunidades as $oportunidad) {
                    // SE CALCULA LA VIGENCIA DE LA OPORTUNIDAD Y LOS MINUTOS RESTANTES HASTA LA VIGENCIA
                    $vigencia = Carbon::parse($oportunidad->vigencia, 'America/Lima');
                    $minutesRemaining = $now->diffInMinutes($vigencia, false);

                    // SE VERIFICA SI LA OPORTUNIDAD ESTÁ VENCIDA (MINUTOS RESTANTES <= 0)
                    if ($minutesRemaining <= 0) {
                        // SE VERIFICA SI LA OPORTUNIDAD YA ESTÁ MARCADA COMO VENCIDA; SI NO LO ESTÁ, SE ACTUALIZA SU ESTADO A "vencida"
                        if (! $dryRun && $oportunidad->estado !== 'vencida') {
                            // SE ACTUALIZA EL ESTADO DE LA OPORTUNIDAD A "vencida" Y SE REGISTRAN LOS CAMBIOS EN LOS CAMPOS "modificado_por" Y "modificado_en"
                            $oportunidad->forceFill([
                                'estado' => 'vencida',
                                'modificado_por' => 'Sistema',
                                'modificado_en' => $now,
                            ])->save();
                        }

                        // SE VERIFICA SI YA SE HA ENVIADO UNA NOTIFICACIÓN PARA ESTA OPORTUNIDAD Y ESTADO "vencida"; SI YA SE HA ENVIADO, SE OMITE LA OPORTUNIDAD
                        if ($this->alreadyNotified($oportunidad->id, 'vencida')) {
                            $skipped++;

                            continue;
                        }

                        // SI NO ES UNA SIMULACIÓN, SE ENVÍA LA NOTIFICACIÓN DE VENCIMIENTO A LOS USUARIOS ACTIVOS
                        if (! $dryRun) {
                            Notification::send(
                                $users,
                                new OportunidadVencimientoNotification($oportunidad->refresh(), 'vencida', 'vencida', true)
                            );
                        }

                        // SE INCREMENTA EL CONTADOR DE OPORTUNIDADES ENVIADAS Y SE OMITE LA OPORTUNIDAD PARA EVITAR ENVÍOS DUPLICADOS
                        $sent++;

                        continue;
                    }

                    // SE BUSCA EL RECORDATORIO CORRESPONDIENTE SEGÚN LOS MINUTOS RESTANTES HASTA LA VIGENCIA DE LA OPORTUNIDAD
                    $reminder = collect(self::REMINDERS)->first(
                        fn (array $item) => $minutesRemaining <= $item['minutes']
                    );

                    // SE VERIFICA SI SE ENCONTRÓ UN RECORDATORIO; SI NO SE ENCONTRÓ, SE OMITE LA OPORTUNIDAD
                    if (! $reminder) {
                        $skipped++;

                        continue;
                    }

                    // SE VERIFICA SI YA SE HA ENVIADO UNA NOTIFICACIÓN PARA ESTA OPORTUNIDAD Y RECORDATORIO; SI YA SE HA ENVIADO, SE OMITE LA OPORTUNIDAD
                    if ($this->alreadyNotified($oportunidad->id, $reminder['key'])) {
                        $skipped++;

                        continue;
                    }

                    // SI NO ES UNA SIMULACIÓN, SE ENVÍA LA NOTIFICACIÓN DE RECORDATORIO A LOS USUARIOS ACTIVOS
                    if (! $dryRun) {
                        Notification::send(
                            $users,
                            // SE ENVÍA LA NOTIFICACIÓN DE RECORDATORIO DE VENCIMIENTO DE OPORTUNIDAD A LOS USUARIOS ACTIVOS CON EL RECORDATORIO CORRESPONDIENTE
                            new OportunidadVencimientoNotification(
                                $oportunidad,
                                $reminder['key'],
                                $reminder['label'],
                            )
                        );
                    }

                    // SE INCREMENTA EL CONTADOR DE OPORTUNIDADES ENVIADAS
                    $sent++;
                }
            });

        // SE DETERMINA EL MODO DE EJECUCIÓN (SIMULACIÓN O ENVÍO REAL) PARA MOSTRARLO EN LA SALIDA
        $mode = $dryRun ? 'simulados' : 'enviados';
        // SE MUESTRA EN LA SALIDA EL NÚMERO DE RECORDATORIOS ENVIADOS Y EL NÚMERO DE OPORTUNIDADES OMITIDAS
        $this->info("Recordatorios {$mode}: {$sent}");
        $this->info("Oportunidades omitidas: {$skipped}");

        // SE RETORNA EL CÓDIGO DE ÉXITO DEL COMANDO
        return self::SUCCESS;
    }

    // SE DEFINE UN MÉTODO PRIVADO PARA VERIFICAR SI YA SE HA ENVIADO UNA NOTIFICACIÓN PARA UNA OPORTUNIDAD Y RECORDATORIO ESPECÍFICO
    private function alreadyNotified(int $licitacionId, string $reminderKey): bool
    {
        // SE CONSULTA LA TABLA DE NOTIFICACIONES PARA VERIFICAR SI YA EXISTE UNA NOTIFICACIÓN PARA LA OPORTUNIDAD Y RECORDATORIO ESPECÍFICO
        return DB::table('notifications')
            ->where('type', OportunidadVencimientoNotification::class)
            // SE FILTRA POR EL ID DE LA OPORTUNIDAD Y EL RECORDATORIO ESPECÍFICO EN LOS DATOS DE LA NOTIFICACIÓN
            ->where('data', 'like', '%"licitacion_id":'.$licitacionId.'%')
            ->where('data', 'like', '%"reminder_key":"'.$reminderKey.'"%')
            // SE VERIFICA SI EXISTE ALGÚN REGISTRO QUE CUMPLA CON LOS CRITERIOS; SI EXISTE, SE RETORNA TRUE, DE LO CONTRARIO, FALSE
            ->exists();
    }
}
