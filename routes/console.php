<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('meta:facebook:sync')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/scheduler-facebook-sync.log'));

// El token de Instagram vence a los 60 días y uno vencido ya no se puede
// renovar: hay que generar otro a mano. Dos veces al día para que un fallo
// suelto (Meta caído, un deploy a esa hora) no cueste nada. Ver
// InstagramTokenService.
Schedule::command('meta:instagram:token')
    ->twiceDaily(4, 16)
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/scheduler-instagram-token.log'));

// Cierra las ventanas de 24 h vencidas y avisa de los clientes que esperan
// respuesta (a los 15 min y cuando la ventana está por cerrar). Ver
// ConversationsWatchCommand.
Schedule::command('crm:vigilar-conversaciones')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Schedule::command('queue:prune-batches --hours=48')
    ->dailyAt('02:10')
    ->withoutOverlapping();
