<?php

namespace App\Console\Commands\Marketplace;

use App\Domains\Marketplace\Services\MarketplaceExpiryService;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Expira listings vencidos, cancela/reembolsa escrows fuera de plazo y libera órdenes abandonadas.
 * Los reconciliadores (marketplace:reconcile*) solo avisan; este comando es el que corrige.
 */
class MarketplaceExpireCommand extends Command
{
    protected $description = 'Expira listings y escrows vencidos y libera órdenes de marketplace abandonadas';
    protected $signature = 'marketplace:expire';

    public function handle(MarketplaceExpiryService $service) : int
    {
        $status = 'SUCCESS';

        try {
            $r = $service->run();
            $output = "Listings expirados: {$r['listings']}, escrows resueltos: {$r['escrows']}, órdenes liberadas: {$r['orders']}, fallos: {$r['failed']}.";
            if ($r['failed'] > 0) {
                $status = 'ERROR';
            }
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error al ejecutar la tarea: %s en archivo %s línea %d', $e->getMessage(), $e->getFile(), $e->getLine());
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }

        $status === 'SUCCESS' ? $this->info($output) : $this->error($output);

        return $status === 'SUCCESS' ? self::SUCCESS : self::FAILURE;
    }
}
