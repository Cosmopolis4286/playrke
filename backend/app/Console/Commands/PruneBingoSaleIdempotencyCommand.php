<?php

namespace App\Console\Commands;

use App\Domains\Games\Bingo\Services\Card\Generate\BingoSaleIdempotency;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

class PruneBingoSaleIdempotencyCommand extends Command
{
    protected $description = 'Borra las claves de idempotencia de ventas del punto de venta más viejas que bingo.sale_idempotency_keep_days';
    protected $signature = 'bingo:prune-sale-idempotency';

    public function handle(BingoSaleIdempotency $idempotency) : void
    {
        $status = 'SUCCESS';

        try {
            $deleted = $idempotency->prune(max(1, (int) config('bingo.sale_idempotency_keep_days', 2)));
            $output = "Claves de idempotencia de venta borradas: {$deleted}.";
            $this->info($output);
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error al ejecutar la tarea: %s en archivo %s línea %d', $e->getMessage(), $e->getFile(), $e->getLine());
            $this->error($output);
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }
    }
}
