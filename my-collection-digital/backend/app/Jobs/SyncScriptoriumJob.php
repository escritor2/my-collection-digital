<?php

namespace App\Jobs;

use App\Services\Modules\Scriptorium\ScriptoriumSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Agendar depois do manual funcionar: routes/console.php -> Schedule::job(...)->hourly() */
class SyncScriptoriumJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public bool $full = false) {}

    public function handle(ScriptoriumSyncService $sync): void
    {
        $sync->sync(full: $this->full);
    }
}
