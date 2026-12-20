<?php

namespace App\Console\Commands;

use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Los enlaces de jugadores externos (/bingo/external/{link}) son la única
 * credencial de esa persona y viajan por WhatsApp/URL. Pasado el plazo de gracia
 * tras terminar (o cancelarse) la sala, se expiran para que un enlace filtrado
 * no sirva indefinidamente. Un jugador con un premio sin resolver conserva el
 * acceso: es su única vía para ver a quién acudir.
 */
class BingoExpireExternalLinksCommand extends Command
{
    /** Premios que aún requieren acción: el jugador debe poder ver su estado. */
    private const UNRESOLVED_PRIZE_STATUSES = ['waiting', 'processing', 'suspended', 'disputed'];
    protected $description = 'Expira los enlaces de jugadores externos de salas terminadas tras el plazo de gracia';
    protected $signature = 'bingo:expire-external-links';

    public function handle() : void
    {
        $status = 'SUCCESS';
        $expired = 0;

        try {
            $days = (int) config('bingo.external_link_grace_days', 7);

            if ($days > 0) {
                $cutoff = now()->subDays($days);
                $cancelledId = GameStatus::codeToId('CANCELLED');

                $roomIds = BingoRoom::query()
                    ->where(fn ($q) => $q
                        ->where('finished_at', '<=', $cutoff)
                        ->when($cancelledId, fn ($c) => $c->orWhere(fn ($x) => $x
                            ->where('status_id', $cancelledId)
                            ->where('updated_at', '<=', $cutoff))))
                    ->pluck('id');

                foreach ($roomIds->chunk(200) as $chunk) {
                    $expired += ExternalPlayer::query()
                        ->where('game_id', \App\Models\Game::getValueByName('BINGO', 'id'))
                        ->whereIn('room_id', $chunk->map(fn ($id) => (string) $id)->all())
                        ->where('status', 'ACTIVE')
                        ->where(fn ($q) => $q->whereNull('expiration_date')->orWhere('expiration_date', '>', now()))
                        ->whereNotIn('id', BingoCardPrize::query()
                            ->whereNotNull('external_player_id')
                            ->whereIn('prize_status', self::UNRESOLVED_PRIZE_STATUSES)
                            ->select('external_player_id'))
                        ->update(['expiration_date' => now()]);
                }
            }

            $output = "Completado. Enlaces expirados: {$expired}.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error general: %s en %s:%d', $e->getMessage(), $e->getFile(), $e->getLine());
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
