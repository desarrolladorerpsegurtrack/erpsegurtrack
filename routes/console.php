<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Log;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:notificar-servicios-por-vencer')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('programaciones:actualizar-estados')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cxc:verificar-vencidos')->dailyAt('00:05')->withoutOverlapping();
Schedule::command('servicios:procesar-bajas-programadas')->dailyAt('07:30')->withoutOverlapping();
Schedule::command('cxc:generar-periodos')->monthlyOn(1, '07:00')->withoutOverlapping();
Schedule::command('tipocambio:actualizar')->cron('0 0,12 * * *')->withoutOverlapping();

Schedule::call(function () {
    Log::info('El programador de Laravel se ejecutó correctamente.');
})->everyFiveMinutes();