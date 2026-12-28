<?php

//COMANDO PARA ENVIAR ALERTAS DE VENCIMIENTO DE HOSTINGS A LOS CLIENTES

namespace App\Console\Commands;

use App\Mail\HostingVencimientoReminder;
use App\Models\Hosting;
use App\Models\HostingAlertaEnviada;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class EnviarAlertasHostings extends Command
{
    // SE DEFINE EL NOMBRE DEL COMANDO Y SUS OPCIONES
    protected $signature = 'hostings:enviar-alertas
        {--dry-run : Simula el proceso sin enviar correos}
        {--today= : Fecha de referencia para pruebas en formato YYYY-MM-DD}';

    // SE DEFINE LA DESCRIPCIÓN DEL COMANDO
    protected $description = 'Envia alertas automaticas de vencimiento de hosting';

    // SE DEFINE EL MÉTODO PRINCIPAL DEL COMANDO
    public function handle(): int
    {
        // SE OBTIENE LA FECHA DE REFERENCIA PARA EL PROCESO
        $todayOption = $this->option('today');
        // SE CREA UN OBJETO CARBON CON LA FECHA DE REFERENCIA O LA FECHA ACTUAL
        $today = $todayOption
            ? Carbon::createFromFormat('Y-m-d', (string) $todayOption)->startOfDay()
            : Carbon::today();
        // SE INICIALIZAN CONTADORES PARA LOS HOSTINGS ENVIADOS Y OMITIDOS
        $sent = 0;
        $skipped = 0;
        $dryRun = (bool) $this->option('dry-run');
        $internalRecipient = config('mail.hosting_alert_internal_recipient');

        // SE CONSULTAN LOS HOSTINGS QUE NO TIENEN RENOVACIÓN PROGRAMADA Y CUYA FECHA DE RENOVACIÓN ESTÁ DENTRO DEL RANGO DE 90 DÍAS A PARTIR DE LA FECHA DE REFERENCIA
        Hosting::query()
            ->where('recordatorios_activos', true)
            ->where('renovacion_programada', false)
            ->whereDate('fecha_renovacion', '>=', $today)
            ->whereDate('fecha_renovacion', '<=', $today->copy()->addDays(90))
            ->orderBy('fecha_renovacion')
            // SE PROCESAN LOS HOSTINGS EN BLOQUES DE 100 PARA EVITAR CARGA EXCESIVA
            ->chunkById(100, function ($hostings) use ($today, $dryRun, $internalRecipient, &$sent, &$skipped): void {
                // SE ITERA SOBRE CADA HOSTING PARA DETERMINAR SI SE DEBE ENVIAR UNA ALERTA
                foreach ($hostings as $hosting) {
                    // SE CALCULA LA FECHA DE RENOVACIÓN Y LOS DÍAS RESTANTES HASTA LA RENOVACIÓN
                    $fechaRenovacion = Carbon::parse($hosting->fecha_renovacion)->startOfDay();
                    $diasRestantes = (int) $today->diffInDays($fechaRenovacion, false);

                    // SE VERIFICA SI EL NÚMERO DE DÍAS RESTANTES ESTÁ EN LA LISTA DE DÍAS PARA ALERTAS DEL HOSTING
                    if (! in_array($diasRestantes, $this->alertDaysFor($hosting), true)) {
                        $skipped++;

                        continue;
                    }

                    // SE VERIFICA SI YA SE HA ENVIADO UNA ALERTA PARA ESTE HOSTING Y NÚMERO DE DÍAS RESTANTES
                    $alreadySent = HostingAlertaEnviada::query()
                        ->where('hosting_id', $hosting->id)
                        ->where('dias_antes', $diasRestantes)
                        ->exists();

                    // SI YA SE HA ENVIADO LA ALERTA, SE OMITE EL HOSTING
                    if ($alreadySent) {
                        $skipped++;

                        continue;
                    }

                    // SE OBTIENE EL CORREO ELECTRÓNICO DEL CLIENTE PARA ENVIAR LA ALERTA
                    $customerEmail = $hosting->correo_hosting ?: null;

                    // SI NO HAY CORREO ELECTRÓNICO DEL CLIENTE, SE OMITE EL HOSTING
                    if (! $customerEmail) {
                        $skipped++;

                        continue;
                    }

                    // SI NO ES UNA SIMULACIÓN, SE ENVÍA EL CORREO ELECTRÓNICO DE ALERTA AL CLIENTE Y SE REGISTRA EL ENVÍO EN LA BASE DE DATOS
                    if (! $dryRun) {
                        $message = Mail::mailer(config('mail.hosting_mailer', 'hosting'))
                            ->to($customerEmail);

                        // SI HAY UN DESTINATARIO INTERNO CONFIGURADO Y ES DIFERENTE DEL CORREO DEL CLIENTE, SE AGREGA COMO COPIA OCULTA (BCC) 
                        if ($internalRecipient && strtolower($customerEmail) !== strtolower((string) $internalRecipient)) {
                            $message->bcc($internalRecipient);
                        }

                        // SE ENVÍA EL CORREO ELECTRÓNICO DE ALERTA UTILIZANDO LA CLASE DE MÁILING HostingVencimientoReminder
                        $message->send(new HostingVencimientoReminder($hosting, $diasRestantes));

                        // SE REGISTRA EL ENVÍO DE LA ALERTA EN LA TABLA hosting_alerta_enviada
                        HostingAlertaEnviada::create([
                            'hosting_id' => $hosting->id,
                            'dias_antes' => $diasRestantes,
                            'correo_destino' => $customerEmail,
                            'correo_copia' => $internalRecipient,
                            'sent_at' => now(),
                        ]);
                    }

                    // SE INCREMENTA EL CONTADOR DE HOSTINGS ENVIADOS
                    $sent++;
                }
            });

        // SE DETERMINA EL MODO DE EJECUCIÓN (SIMULACIÓN O ENVÍO REAL) PARA MOSTRARLO EN LA SALIDA
        $mode = $dryRun ? 'simulados' : 'enviados';

        // SE MUESTRA EN LA SALIDA EL NÚMERO DE RECORDATORIOS ENVIADOS Y EL NÚMERO DE HOSTINGS OMITIDOS
        $this->info("Recordatorios {$mode}: {$sent}");
        $this->info("Hostings omitidos: {$skipped}");

        // SE RETORNA EL CÓDIGO DE ÉXITO DEL COMANDO
        return self::SUCCESS;
    }

    /**
     * @return array<int>
     */
    // SE DEFINE UN MÉTODO PRIVADO PARA OBTENER LOS DÍAS DE ALERTA SEGÚN EL TIPO DE SUSCRIPCIÓN DEL HOSTING
    private function alertDaysFor(Hosting $hosting): array
    {
        // SI LA SUSCRIPCIÓN ES ANUAL, SE DEVUELVE UN ARREGLO CON LOS DÍAS DE ALERTA ESPECÍFICOS PARA SUSCRIPCIONES ANUALES
        if ($hosting->suscripcion === 'ANUAL') {
            return [90, 60, 30, 15, 3, 2, 1, 0];
        }

        // SI LA SUSCRIPCIÓN ES MENSUAL, SE DEVUELVE UN ARREGLO CON LOS DÍAS DE ALERTA ESPECÍFICOS PARA SUSCRIPCIONES MENSUALES
        return [7, 4, 3, 2, 1, 0];
    }
}
