<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('licencias:enviar-alertas')
    ->dailyAt('10:00')
    ->timezone('America/Lima')
    ->withoutOverlapping();

Schedule::command('hostings:enviar-alertas')
    ->dailyAt('10:00')
    ->timezone('America/Lima')
    ->withoutOverlapping();

Schedule::command('oportunidades:enviar-alertas')
    ->everyFiveMinutes()
    ->timezone('America/Lima')
    ->withoutOverlapping();

Schedule::command('servicios:procesar-renovaciones')
    ->dailyAt('00:10')
    ->timezone('America/Lima')
    ->withoutOverlapping();

Schedule::command('cheques:enviar-alertas')
    ->dailyAt('09:00')
    ->timezone('America/Lima')
    ->withoutOverlapping();

Artisan::command('cobranza:enviar-recordatorios', function () {
    $servicio = app(\App\Services\ComunicacionesCobranzaService::class);
    $servicio->detectarAbandonados();
    if (! config('contabilidad.enviar_correos')) {
        $this->info('Envíos financieros deshabilitados.');
        return;
    }
    \App\Models\CuentaPorCobrar::query()->where('cobranza_automatica', true)
        ->where('saldo', '>', 0)->eachById(fn ($cuenta) => $servicio->procesar($cuenta->id));
})->dailyAt('10:00')->timezone('America/Lima')->withoutOverlapping();


if (app()->environment(['local', 'testing'])) {
    Artisan::command('cobranza:previsualizar {--cuenta=} {--today=}', function () {
        return $this->call('cobranza:probar', [
            '--cuenta' => $this->option('cuenta'), '--today' => $this->option('today'),
            '--html' => true, '--dry-run' => true,
        ]);
    })->purpose('Genera el HTML de una cuenta real en almacenamiento privado, sin enviar correos');
}
