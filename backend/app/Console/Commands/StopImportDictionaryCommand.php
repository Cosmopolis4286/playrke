<?php

namespace App\Console\Commands;

use App\Domains\Games\Stop\Services\StopDictionaryImporter;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

class StopImportDictionaryCommand extends Command
{
    protected $description = 'Carga el diccionario de Stop desde los archivos de palabras (solo añade; no toca lo existente)';
    protected $signature = 'stop:import-dictionary {--locale= : Solo este idioma (en, es)} {--path= : Directorio de origen} {--dry-run : Solo cuenta, sin escribir}';

    public function handle(StopDictionaryImporter $importer) : int
    {
        $dryRun = (bool) $this->option('dry-run');
        $status = 'SUCCESS';

        try {
            $r = $importer->import($this->option('path') ?: null, $this->option('locale') ?: null, $dryRun);
            $output = ($dryRun ? 'Stop (simulación): se añadirían ' : 'Stop: añadidas ') . "{$r['added']} palabras ({$r['existing']} ya existían, {$r['invalid']} descartadas por formato)."
                . ($r['missing_categories'] ? ' Categorías inexistentes: ' . implode(', ', $r['missing_categories']) . '.' : '');
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = 'Error al importar el diccionario: ' . $e->getMessage();
            $this->error($output);
        }

        if (isset($r) && $this->output->isVerbose()) {
            $this->table(['Archivo', 'Nuevas', 'Existentes', 'Descartadas'], collect($r['by_file'])->map(fn ($s, $k) => [$k, $s['added'], $s['existing'], $s['invalid']])->values()->all());
        }

        if (! $dryRun) {
            try {
                app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
            } catch (Throwable $logEx) {
                $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
            }
        }

        if ($status === 'SUCCESS') {
            $this->info($output);
        }

        return $status === 'SUCCESS' ? self::SUCCESS : self::FAILURE;
    }
}
