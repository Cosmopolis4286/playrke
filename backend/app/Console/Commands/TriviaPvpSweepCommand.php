<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Services\TriviaPvpMatcher;
use App\Domains\Games\Trivia\Services\TriviaPvpQueue;
use App\Domains\Games\Trivia\Services\TriviaPvpTableService;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Red de seguridad de Trivia PvP: vence las búsquedas sin mesa (no hay nada que reembolsar: la entrada se cobra al
 * emparejar), libera tickets que quedaron a medias, arma las mesas pendientes y borra tickets antiguos.
 */
class TriviaPvpSweepCommand extends Command
{
    protected $description = 'Trivia PvP: vence búsquedas, arma mesas pendientes y limpia tickets antiguos';
    protected $signature = 'trivia:pvp-sweep';

    public function handle(TriviaPvpQueue $queue, TriviaPvpMatcher $matcher, TriviaPvpTableService $tables) : void
    {
        $status = 'SUCCESS';

        try {
            $recovered = $tables->recoverStuck();
            $released = $queue->releaseStuckMatching();
            $expired = $queue->expireStale();
            $tables = 0;

            foreach ($matcher->readyBuckets() as $bucket) {
                $tables += $matcher->matchBucket($bucket['currency_id'], (float) $bucket['entry_fee'], $bucket['size']);
            }

            foreach ($matcher->readyChallenges() as $code) {
                $tables += $matcher->matchChallenge($code) ? 1 : 0;
            }

            $pruned = (int) now()->format('i') === 0 ? $queue->prune() : 0;
            $output = "Trivia PvP: {$tables} mesas armadas, {$expired} búsquedas vencidas, {$released} liberadas, {$recovered} mesas rescatadas, {$pruned} tickets borrados.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = 'Error al ejecutar la tarea: ' . $e->getMessage();
            $this->error($output);
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }

        if ($status === 'SUCCESS') {
            $this->info($output);
        }
    }
}
