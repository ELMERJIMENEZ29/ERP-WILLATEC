<?php

// COMANDO PARA ENVIAR ALERTAS DE VENCIMIENTO DE LICENCIAS A LOS CLIENTES

namespace App\Console\Commands;

use App\Mail\LicenciaVencimientoReminder;
use App\Models\Licencia;
use App\Models\LicenciaAlertaEnviada;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class EnviarAlertasLicencias extends Command
{
    // SE DEFINE EL NOMBRE DEL COMANDO Y SUS OPCIONES
    protected $signature = 'licencias:enviar-alertas
        {--dry-run : Simula el proceso sin enviar correos}
        {--today= : Fecha de referencia para pruebas en formato YYYY-MM-DD}';

    // SE DEFINE LA DESCRIPCIÓN DEL COMANDO
    protected $description = 'Envia alertas automaticas de vencimiento de licencias';

    // SE DEFINE UNA CONSTANTE PARA EL CORREO ELECTRÓNICO INTERNO QUE RECIBIRÁ COPIA DE LOS CORREOS ENVIADOS
    private const INTERNAL_RECIPIENT = 'luis.lopez@willatec.com';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // SE OBTIENE LA FECHA DE REFERENCIA PARA EL PROCESO
        $todayOption = $this->option('today');
        // SE CREA UN OBJETO CARBON CON LA FECHA DE REFERENCIA O LA FECHA ACTUAL
        $today = $todayOption
            ? Carbon::createFromFormat('Y-m-d', (string) $todayOption)->startOfDay()
            : Carbon::today();
        // SE INICIALIZAN CONTADORES PARA LAS LICENCIAS ENVIADAS Y OMITIDAS
        $sent = 0;
        $skipped = 0;
        $dryRun = (bool) $this->option('dry-run');

        //  SE CONSULTAN LAS LICENCIAS QUE NO TIENEN RENOVACIÓN PROGRAMADA Y CUYA FECHA DE RENOVACIÓN ESTÁ DENTRO DEL RANGO DE 90 DÍAS A PARTIR DE LA FECHA DE REFERENCIA
        Licencia::query()
            ->where('recordatorios_activos', true)
            ->where('renovacion_programada', false)
            ->whereDate('fecha_renovacion', '>=', $today)
            ->whereDate('fecha_renovacion', '<=', $today->copy()->addDays(90))
            ->orderBy('fecha_renovacion')
            // SE PROCESAN LAS LICENCIAS EN BLOQUES DE 100 PARA EVITAR CARGA EXCESIVA
            ->chunkById(100, function ($licencias) use ($today, $dryRun, &$sent, &$skipped): void {
                // SE ITERA SOBRE CADA LICENCIA PARA DETERMINAR SI SE DEBE ENVIAR UNA ALERTA
                foreach ($licencias as $licencia) {
                    // SE CALCULA LA FECHA DE RENOVACIÓN Y LOS DÍAS RESTANTES HASTA LA RENOVACIÓN
                    $fechaRenovacion = Carbon::parse($licencia->fecha_renovacion)->startOfDay();
                    $diasRestantes = (int) $today->diffInDays($fechaRenovacion, false);

                    // SE VERIFICA SI EL NÚMERO DE DÍAS RESTANTES ESTÁ EN LA LISTA DE DÍAS PARA ALERTAS DE LA LICENCIA
                    if (! in_array($diasRestantes, $this->alertDaysFor($licencia), true)) {
                        $skipped++;

                        continue;
                    }

                    // SE VERIFICA SI YA SE HA ENVIADO UNA ALERTA PARA ESTA LICENCIA Y NÚMERO DE DÍAS RESTANTES
                    $alreadySent = LicenciaAlertaEnviada::query()
                        ->where('licencia_id', $licencia->id)
                        ->where('dias_antes', $diasRestantes)
                        ->exists();

                    // SI YA SE HA ENVIADO LA ALERTA, SE OMITE LA LICENCIA
                    if ($alreadySent) {
                        $skipped++;

                        continue;
                    }

                    // SE OBTIENE EL CORREO ELECTRÓNICO DEL CLIENTE PARA ENVIAR LA ALERTA
                    $customerEmail = $licencia->correo_licencia ?: null;

                    // SI NO HAY CORREO ELECTRÓNICO DEL CLIENTE, SE OMITE LA LICENCIA
                    if (! $customerEmail) {
                        $skipped++;

                        continue;
                    }

                    // SI NO ES UNA SIMULACIÓN, SE ENVÍA EL CORREO ELECTRÓNICO DE ALERTA Y SE REGISTRA EL ENVÍO EN LA BASE DE DATOS
                    if (! $dryRun) {
                        $message = Mail::to($customerEmail);

                        // SI EL CORREO DEL CLIENTE NO ES EL MISMO QUE EL CORREO INTERNO, SE AGREGA EL CORREO INTERNO COMO COPIA OCULTA
                        if (strtolower($customerEmail) !== strtolower(self::INTERNAL_RECIPIENT)) {
                            $message->bcc(self::INTERNAL_RECIPIENT);
                        }

                        // SE ENVÍA EL CORREO ELECTRÓNICO DE ALERTA AL CLIENTE Y SE REGISTRA EL ENVÍO EN LA BASE DE DATOS
                        $message->send(new LicenciaVencimientoReminder($licencia, $diasRestantes));

                        // SE REGISTRA EL ENVÍO DE LA ALERTA EN LA BASE DE DATOS PARA EVITAR ENVÍOS DUPLICADOS
                        LicenciaAlertaEnviada::create([
                            'licencia_id' => $licencia->id,
                            'dias_antes' => $diasRestantes,
                            'correo_destino' => $customerEmail,
                            'correo_copia' => self::INTERNAL_RECIPIENT,
                            'sent_at' => now(),
                        ]);
                    }

                    // SE INCREMENTA EL CONTADOR DE LICENCIAS ENVIADAS
                    $sent++;
                }
            });

        // SE DETERMINA EL MODO DE EJECUCIÓN (SIMULACIÓN O ENVÍO REAL) PARA MOSTRARLO EN LA SALIDA
        $mode = $dryRun ? 'simulados' : 'enviados';

        // SE MUESTRA EN LA SALIDA EL NÚMERO DE RECORDATORIOS ENVIADOS Y EL NÚMERO DE LICENCIAS OMITIDAS
        $this->info("Recordatorios {$mode}: {$sent}");
        $this->info("Licencias omitidas: {$skipped}");

        // SE RETORNA EL CÓDIGO DE ÉXITO DEL COMANDO
        return self::SUCCESS;
    }

    /**
     * @return array<int>
     */
    // SE DEFINE UN MÉTODO PRIVADO PARA OBTENER LOS DÍAS DE ALERTA SEGÚN EL TIPO DE SUSCRIPCIÓN DE LA LICENCIA
    private function alertDaysFor(Licencia $licencia): array
    {
        // SI LA SUSCRIPCIÓN ES ANUAL, SE DEVUELVE UN ARREGLO CON LOS DÍAS DE ALERTA ESPECÍFICOS PARA SUSCRIPCIONES ANUALES
        if ((int) $licencia->suscripcion_meses >= 12) {
            return [90, 60, 30, 15, 3, 2, 1, 0];
        }

        // SI LA SUSCRIPCIÓN ES MENOR A 12 MESES, SE DEVUELVE UN ARREGLO CON LOS DÍAS DE ALERTA ESPECÍFICOS PARA SUSCRIPCIONES MENORES A 12 MESES
        return [7, 4, 3, 2, 1, 0];
    }
}
