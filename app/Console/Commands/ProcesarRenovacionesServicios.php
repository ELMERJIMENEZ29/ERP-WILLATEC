<?php

// COMANDO PARA PROCESAR RENOVACIONES PROGRAMADAS DE LICENCIAS Y HOSTING

namespace App\Console\Commands;

use App\Mail\HostingRenovacionGracias;
use App\Mail\LicenciaRenovacionGracias;
use App\Models\Hosting;
use App\Models\Licencia;
use App\Models\User;
use App\Notifications\ServicioRenovacionNotification;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ProcesarRenovacionesServicios extends Command
{
    // SE DEFINE EL NOMBRE DEL COMANDO Y SUS OPCIONES
    protected $signature = 'servicios:procesar-renovaciones {--dry-run}';

    // SE DEFINE LA DESCRIPCIÓN DEL COMANDO
    protected $description = 'Procesa renovaciones programadas de licencias y hosting';

    // SE DEFINE EL MÉTODO PRINCIPAL QUE SE EJECUTA CUANDO SE LLAMA AL COMANDO
    public function handle(): int
    {
        // SE OBTIENE LA FECHA ACTUAL EN LA ZONA HORARIA DE LIMA
        $today = Carbon::today('America/Lima');
        // SE OBTIENE EL VALOR DE LA OPCIÓN "dry-run" PARA DETERMINAR SI SE APLICAN LOS CAMBIOS O SOLO SE PREVISUALIZAN
        $dryRun = (bool) $this->option('dry-run');
        //  SE INICIALIZA UN CONTADOR PARA LAS RENOVACIONES PROCESADAS
        $renewed = 0;

        // SE VERIFICA SI EXISTE LA TABLA DE LICENCIAS; SI EXISTE, SE PROCESAN LAS RENOVACIONES PROGRAMADAS DE LICENCIAS
        if (Schema::hasTable('licencias')) {
            // SE CONSULTAN LAS LICENCIAS QUE TIENEN RENOVACIÓN PROGRAMADA Y CUYA FECHA DE RENOVACIÓN ES MENOR O IGUAL A LA FECHA ACTUAL
            Licencia::query()
                ->where('renovacion_programada', true)
                ->whereDate('renovacion_programada_para', '<=', $today)
                // SE PROCESAN LAS LICENCIAS EN BLOQUES DE 100 PARA EVITAR CARGA EXCESIVA
                ->chunkById(100, function ($licencias) use ($dryRun, &$renewed): void {
                    // SE ITERA SOBRE CADA LICENCIA PARA PROCESAR SU RENOVACIÓN
                    foreach ($licencias as $licencia) {
                        // SI SE ESTÁ SIMULANDO EL PROCESO (DRY RUN), SE MUESTRA UN MENSAJE INDICANDO QUE LA LICENCIA ESTÁ LISTA PARA RENOVAR Y SE CONTINÚA CON LA SIGUIENTE LICENCIA
                        if ($dryRun) {
                            $this->line("Licencia {$licencia->id} lista para renovar.");

                            continue;
                        }

                        // SI NO SE ESTÁ SIMULANDO EL PROCESO, SE LLAMA AL MÉTODO PARA RENOVAR LA LICENCIA Y SE INCREMENTA EL CONTADOR DE RENOVACIONES PROCESADAS
                        $this->renovarLicencia($licencia);
                        $renewed++;
                    }
                });
        } else {
            // SI NO EXISTE LA TABLA DE LICENCIAS, SE MUESTRA UNA ADVERTENCIA INDICANDO QUE SE OMITIÓ EL PROCESAMIENTO DE LICENCIAS
            $this->warn('Tabla licencias no encontrada. Se omitio el procesamiento de licencias.');
        }

        // SE VERIFICA SI EXISTE LA TABLA DE HOSTINGS; SI EXISTE, SE PROCESAN LAS RENOVACIONES PROGRAMADAS DE HOSTINGS
        if (Schema::hasTable('hostings')) {
            // SE CONSULTAN LOS HOSTINGS QUE TIENEN RENOVACIÓN PROGRAMADA Y CUYA FECHA DE RENOVACIÓN ES MENOR O IGUAL A LA FECHA ACTUAL
            Hosting::query()
                ->where('renovacion_programada', true)
                ->whereDate('renovacion_programada_para', '<=', $today)
                // SE PROCESAN LOS HOSTINGS EN BLOQUES DE 100 PARA EVITAR CARGA EXCESIVA
                ->chunkById(100, function ($hostings) use ($dryRun, &$renewed): void {
                    foreach ($hostings as $hosting) {
                        // SI SE ESTÁ SIMULANDO EL PROCESO (DRY RUN), SE MUESTRA UN MENSAJE INDICANDO QUE EL HOSTING ESTÁ LISTO PARA RENOVAR Y SE CONTINÚA CON EL SIGUIENTE HOSTING
                        if ($dryRun) {
                            $this->line("Hosting {$hosting->id} listo para renovar.");

                            continue;
                        }

                        // SI NO SE ESTÁ SIMULANDO EL PROCESO, SE LLAMA AL MÉTODO PARA RENOVAR EL HOSTING Y SE INCREMENTA EL CONTADOR DE RENOVACIONES PROCESADAS
                        $this->renovarHosting($hosting);
                        $renewed++;
                    }
                });
        } else {
            // SI NO EXISTE LA TABLA DE HOSTINGS, SE MUESTRA UNA ADVERTENCIA INDICANDO QUE SE OMITIÓ EL PROCESAMIENTO DE HOSTINGS
            $this->warn('Tabla hostings no encontrada. Se omitio el procesamiento de hosting.');
        }

        // SE MUESTRA UN MENSAJE INDICANDO EL NÚMERO DE RENOVACIONES PROCESADAS
        $this->info("Renovaciones procesadas: {$renewed}");

        return self::SUCCESS;
    }

    // SE DEFINE EL MÉTODO PARA RENOVAR UNA LICENCIA, ACTUALIZANDO SUS FECHAS Y CAMPOS RELACIONADOS, ELIMINANDO ALERTAS ENVIADAS Y ENVIANDO NOTIFICACIONES
    private function renovarLicencia(Licencia $licencia): void
    {
        // SE RESUELVE EL NÚMERO DE MESES PARA LA RENOVACIÓN SEGÚN EL MODO Y LOS MESES ESPECIFICADOS EN LA LICENCIA
        $meses = $this->resolveMeses($licencia->renovacion_modo, $licencia->renovacion_meses);
        // SE CALCULA LA FECHA DE INICIO Y FIN DE LA RENOVACIÓN BASÁNDOSE EN LA FECHA PROGRAMADA PARA LA RENOVACIÓN Y EL NÚMERO DE MESES
        $inicio = Carbon::parse($licencia->renovacion_programada_para);
        // SE CALCULA LA FECHA DE FIN SUMANDO LOS MESES A LA FECHA DE INICIO Y RESTANDO UN DÍA PARA OBTENER EL ÚLTIMO DÍA DEL PERÍODO DE SUSCRIPCIÓN
        $fin = $inicio->copy()->addMonthsNoOverflow($meses)->subDay();

        // SE ACTUALIZAN LOS CAMPOS DE LA LICENCIA CON LAS NUEVAS FECHAS Y SE RESETEAN LOS CAMPOS RELACIONADOS CON LA RENOVACIÓN PROGRAMADA
        $licencia->update([
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_renovacion' => $fin->toDateString(),
            'suscripcion_meses' => $meses,
            'renovacion_programada' => false,
            'renovacion_modo' => null,
            'renovacion_meses' => null,
            'renovacion_programada_para' => null,
            'renovacion_programada_at' => null,
            'renovacion_programada_por' => null,
        ]);

        // SE ELIMINAN LAS ALERTAS ENVIADAS RELACIONADAS CON LA LICENCIA Y SE ENVÍA UN CORREO DE AGRADECIMIENTO POR LA RENOVACIÓN
        $licencia->alertasEnviadas()->delete();
        $this->sendLicenciaRenovacionGracias($licencia->refresh());

        // SE NOTIFICA A LOS ADMINISTRADORES DEL SISTEMA SOBRE LA RENOVACIÓN AUTOMÁTICA DE LA LICENCIA
        $this->notifyAdmins(new ServicioRenovacionNotification(
            'licencia',
            $licencia->id,
            'Licencia renovada automaticamente',
            "Segun la programacion, se renovo la licencia {$licencia->producto} de {$licencia->empresa}.",
            '/servicios/licencias',
            [
                'fecha_inicio' => $inicio->toDateString(),
                'fecha_renovacion' => $fin->toDateString(),
                'renovacion_meses' => $meses,
            ]
        ));
    }

    // SE DEFINE EL MÉTODO PARA RENOVAR UN HOSTING, ACTUALIZANDO SUS FECHAS Y CAMPOS RELACIONADOS, ELIMINANDO ALERTAS ENVIADAS Y ENVIANDO NOTIFICACIONES
    private function renovarHosting(Hosting $hosting): void
    {
        // SE RESUELVE EL MODO DE RENOVACIÓN (MENSUAL O ANUAL) Y EL NÚMERO DE MESES PARA LA RENOVACIÓN SEGÚN EL MODO Y LOS MESES ESPECIFICADOS EN EL HOSTING
        $modo = $hosting->renovacion_modo === 'MENSUAL' ? 'MENSUAL' : 'ANUAL';
        // SE CALCULA LA FECHA DE INICIO Y FIN DE LA RENOVACIÓN BASÁNDOSE EN LA FECHA PROGRAMADA PARA LA RENOVACIÓN Y EL NÚMERO DE MESES
        $meses = $this->resolveMeses($modo, $hosting->renovacion_meses);
        // SE CALCULA LA FECHA DE INICIO A PARTIR DE LA FECHA PROGRAMADA PARA LA RENOVACIÓN Y LA FECHA DE FIN SUMANDO LOS MESES A LA FECHA DE INICIO Y RESTANDO UN DÍA PARA OBTENER EL ÚLTIMO DÍA DEL PERÍODO DE SUSCRIPCIÓN
        $inicio = Carbon::parse($hosting->renovacion_programada_para);
        // SE CALCULA LA FECHA DE FIN SUMANDO LOS MESES A LA FECHA DE INICIO Y RESTANDO UN DÍA PARA OBTENER EL ÚLTIMO DÍA DEL PERÍODO DE SUSCRIPCIÓN
        $fin = $inicio->copy()->addMonthsNoOverflow($meses)->subDay();

        // SE ACTUALIZAN LOS CAMPOS DEL HOSTING CON LAS NUEVAS FECHAS Y SE RESETEAN LOS CAMPOS RELACIONADOS CON LA RENOVACIÓN PROGRAMADA
        $hosting->update([
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_renovacion' => $fin->toDateString(),
            'suscripcion' => $modo,
            'renovacion_programada' => false,
            'renovacion_modo' => null,
            'renovacion_meses' => null,
            'renovacion_programada_para' => null,
            'renovacion_programada_at' => null,
            'renovacion_programada_por' => null,
        ]);

        // SE ELIMINAN LAS ALERTAS ENVIADAS RELACIONADAS CON EL HOSTING Y SE ENVÍA UN CORREO DE AGRADECIMIENTO POR LA RENOVACIÓN
        $hosting->alertasEnviadas()->delete();
        $this->sendHostingRenovacionGracias($hosting->refresh());

        // SE NOTIFICA A LOS ADMINISTRADORES DEL SISTEMA SOBRE LA RENOVACIÓN AUTOMÁTICA DEL HOSTING
        $this->notifyAdmins(new ServicioRenovacionNotification(
            'hosting',
            $hosting->id,
            'Hosting renovado automaticamente',
            "Segun la programacion, se renovo el hosting {$hosting->dominio} de {$hosting->empresa}.",
            '/servicios/hosting',
            [
                'fecha_inicio' => $inicio->toDateString(),
                'fecha_renovacion' => $fin->toDateString(),
                'renovacion_meses' => $meses,
            ]
        ));
    }

    // SE DEFINE EL MÉTODO PARA RESOLVER EL NÚMERO DE MESES PARA LA RENOVACIÓN SEGÚN EL MODO Y LOS MESES ESPECIFICADOS
    private function resolveMeses(?string $modo, ?int $meses): int
    {
        // SI EL MODO ES "MENSUAL", SE DEVUELVE EL NÚMERO DE MESES ESPECIFICADO, ASEGURÁNDOSE DE QUE SEA AL MENOS 1; SI EL MODO ES "ANUAL", SE DEVUELVE 12 MESES
        return $modo === 'MENSUAL' ? max(1, (int) $meses) : 12;
    }

    // SE DEFINE EL MÉTODO PARA NOTIFICAR A LOS ADMINISTRADORES DEL SISTEMA SOBRE LA RENOVACIÓN AUTOMÁTICA DE UN SERVICIO
    private function notifyAdmins(ServicioRenovacionNotification $notification): void
    {
        // SE OBTIENEN LOS USUARIOS CON ROL DE "superadmin" O "admin" Y SE LES ENVÍA LA NOTIFICACIÓN
        User::role(['superadmin', 'admin'])->get()->each->notify($notification);
    }

    // SE DEFINE EL MÉTODO PARA ENVIAR UN CORREO DE AGRADECIMIENTO POR LA RENOVACIÓN DE UNA LICENCIA
    private function sendLicenciaRenovacionGracias(Licencia $licencia): void
    {
        // SE OBTIENE EL CORREO DEL CLIENTE ASOCIADO A LA LICENCIA; SI NO HAY CORREO, SE RETORNA SIN HACER NADA
        $customerEmail = $licencia->correo_licencia ?: null;

        if (! $customerEmail) {
            return;
        }

        // SE INTENTA ENVIAR EL CORREO DE AGRADECIMIENTO; SI HAY UN ERROR, SE REPORTA EL EXCEPCIÓN
        try {
            $message = Mail::to($customerEmail);

            // SE ENVÍA UNA COPIA OCULTA A LUIS LOPEZ SI EL CORREO DEL CLIENTE NO ES EL MISMO QUE EL DE LUIS LOPEZ
            if (strtolower($customerEmail) !== 'luis.lopez@willatec.com') {
                $message->bcc('luis.lopez@willatec.com');
            }

            // SE ENVÍA EL CORREO UTILIZANDO LA CLASE DE MÁILING "LicenciaRenovacionGracias" CON LA LICENCIA COMO DATOS
            $message->send(new LicenciaRenovacionGracias($licencia));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    // SE DEFINE EL MÉTODO PARA ENVIAR UN CORREO DE AGRADECIMIENTO POR LA RENOVACIÓN DE UN HOSTING
    private function sendHostingRenovacionGracias(Hosting $hosting): void
    {
        // SE OBTIENE EL CORREO DEL CLIENTE ASOCIADO AL HOSTING; SI NO HAY CORREO, SE RETORNA SIN HACER NADA
        $customerEmail = $hosting->correo_hosting ?: null;
        // SE OBTIENE EL CORREO DEL DESTINATARIO INTERNO PARA ALERTAS DE HOSTING DESDE LA CONFIGURACIÓN
        $internalRecipient = config('mail.hosting_alert_internal_recipient');

        // SI NO HAY CORREO DEL CLIENTE, SE RETORNA SIN HACER NADA
        if (! $customerEmail) {
            return;
        }

        // SE INTENTA ENVIAR EL CORREO DE AGRADECIMIENTO; SI HAY UN ERROR, SE REPORTA EL EXCEPCIÓN
        try {
            // SE CREA EL MENSAJE DE CORREO UTILIZANDO EL MAILER CONFIGURADO PARA HOSTING Y SE ENVÍA AL CORREO DEL CLIENTE
            $message = Mail::mailer(config('mail.hosting_mailer', 'hosting'))
                ->to($customerEmail);

            // SI HAY UN DESTINATARIO INTERNO CONFIGURADO Y EL CORREO DEL CLIENTE NO ES EL MISMO QUE EL DEL DESTINATARIO INTERNO, SE AGREGA UNA COPIA OCULTA AL DESTINATARIO INTERNO
            if ($internalRecipient && strtolower($customerEmail) !== strtolower((string) $internalRecipient)) {
                $message->bcc($internalRecipient);
            }

            // SE ENVÍA EL CORREO UTILIZANDO LA CLASE DE MÁILING "HostingRenovacionGracias" CON EL HOSTING COMO DATOS
            $message->send(new HostingRenovacionGracias($hosting));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
