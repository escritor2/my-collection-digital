<?php

namespace App\Console\Commands;

use App\Services\Modules\Scriptorium\ScriptoriumSyncService;
use Illuminate\Console\Command;

class SyncScriptorium extends Command
{
    protected $signature = 'scriptorium:sync {--full : Lista completa e reconcilia remoções}';

    protected $description = 'Sincroniza livros/capítulos publicados do Scriptorium (idempotente)';

    public function handle(ScriptoriumSyncService $sync): int
    {
        if (! config('scriptorium.base_url') || ! config('scriptorium.api_key')) {
            $this->warn('Integração com o Scriptorium desligada (SCRIPTORIUM_BASE_URL/API_KEY não configurados).');

            return self::SUCCESS;
        }
        try {
            $report = $sync->sync(full: (bool) $this->option('full'));
        } catch (\Throwable $e) {
            $this->error('Falha na sincronização: '.$e->getMessage());

            return self::FAILURE;
        }
        foreach ($report as $k => $v) {
            $this->line("{$k}: {$v}");
        }

        return self::SUCCESS;
    }
}
