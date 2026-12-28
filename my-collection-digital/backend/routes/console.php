<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Mescla Scriptorium: sincroniza o catálogo de hora em hora.
// Sem SCRIPTORIUM_BASE_URL/API_KEY configurados, o comando apenas
// registra que a integração está desligada e não quebra o agendador.
Schedule::command('scriptorium:sync')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
