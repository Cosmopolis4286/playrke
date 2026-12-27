<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\ValueObjects\BingoRoomCapacityRules;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use Illuminate\Console\Command;

/**
 * Cuántos workers de 'bingo-draw' hacen falta para las salas programadas, según el solapamiento real.
 *
 * Cada sorteo ocupa un proceso durante toda la ronda (duerme entre fichas), así que los workers necesarios
 * son las salas que se sortean A LA VEZ, no las que hay. Se usa la duración máxima de cada ronda (todas las
 * fichas), que es la cota conservadora: casi siempre una ronda termina antes, al salir el primer ganador.
 */
final class BingoDrawCapacityCommand extends Command
{
    /** Memoria por cartón en juego (KB): medido con 10 000 cartones, 36 MB de matrices; con relaciones y margen, ~4. */
    private const KB_PER_CARD = 4;
    /** Respaldo para reanudar una sala tras un worker caído sin esperar a que otra termine. */
    private const RECOVERY_RESERVE = 1;

    protected $description = 'Calcula cuántos workers de bingo-draw (BINGO_DRAW_WORKERS) hacen falta según las salas programadas que se solapan';

    protected $signature = 'bingo:draw-capacity
        {--hours=24 : Horizonte hacia adelante a evaluar}
        {--host-chip-seconds=30 : Segundos por bola que se suponen en salas de ritmo manual (presentador)}
        {--worker-mb=80 : Memoria supuesta por worker (arranque ~60 MB medido + margen)}';

    public function handle() : int
    {
        $now = now()->timestamp;
        $horizon = $now + max(1, (int) $this->option('hours')) * 3600;
        $hostChipSeconds = max(1, (int) $this->option('host-chip-seconds'));
        $pauseDefault = (int) config('bingo.round_pause_seconds', 30);
        $workerMb = (int) $this->option('worker-mb');

        $rooms = BingoRoom::query()
            ->whereHas('status', fn ($q) => $q->whereIn('code', ['ACTIVE', 'IN_PROGRESS']))
            ->whereHas('config', fn ($q) => $q->whereNotNull('unix_date')->where('unix_date', '<=', $horizon)->where('unix_date', '>=', $now - 6 * 3600))
            ->with('config:id,room_id,unix_date,time_chip,rounds,game_variant,draw_pacing,round_pause_seconds,max_cards_to_start')
            ->get(['id', 'uuid_code']);

        $slots = [];
        foreach ($rooms as $room) {
            $config = $room->config;
            $variant = $config->game_variant ?: BingoVariant::BINGO_75;
            $interval = $config->draw_pacing === 'HOST'
                ? $hostChipSeconds
                : ((int) $config->time_chip > 0 ? (int) $config->time_chip : 5);
            $duration = BingoVariant::totalChips($variant) * $interval;
            $pause = (int) ($config->round_pause_seconds ?? $pauseDefault);

            for ($round = 0, $rounds = max(1, (int) $config->rounds); $round < $rounds; $round++) {
                $start = (int) $config->unix_date + $round * ($duration + $pause);
                if ($start + $duration <= $now || $start > $horizon) {
                    continue;
                }
                // Cada sorteo carga en memoria todos sus cartones: ~4 KB por cartón medido (matriz + relaciones), tope 10 000 por sala.
                $cards = min(BingoRoomCapacityRules::MAX_CARDS, max(0, (int) $config->max_cards_to_start));
                $slots[] = [
                    'room' => (string) $room->uuid_code,
                    'start' => max($start, $now),
                    'end' => $start + $duration,
                    'mb' => $workerMb + $cards * self::KB_PER_CARD / 1024,
                ];
            }
        }

        [$peak, $peakAt, $peakRooms, $peakMb] = $this->peak($slots);
        $recommended = $peak + ($peak > 0 ? self::RECOVERY_RESERVE : 0);
        $configured = (int) config('bingo.draw_workers', 3);

        $this->line(sprintf('Salas con sorteo en el horizonte: %d (%d rondas)', $rooms->count(), count($slots)));
        $this->line(sprintf('Pico de sorteos simultáneos: %d%s', $peak, $peak > 0 ? ' hacia ' . date('Y-m-d H:i', $peakAt) . ' UTC' : ''));
        if ($peakRooms !== []) {
            $this->line('  Salas en el pico: ' . implode(', ', array_map(fn ($code) => strtoupper(substr($code, 0, 8)), $peakRooms)));
        }
        $this->line(sprintf('Workers recomendados: %d (pico + %d de reserva para reanudar una sala caída)', $recommended, $peak > 0 ? self::RECOVERY_RESERVE : 0));
        $this->line(sprintf('Workers configurados (BINGO_DRAW_WORKERS): %d', $configured));
        $this->line(sprintf('Memoria estimada en el pico: ~%d MB (base %d MB por worker + ~%d KB por cartón de cada sala en juego)', (int) ceil($peakMb), $workerMb, self::KB_PER_CARD));

        if ($configured < $recommended) {
            $this->warn(sprintf('Faltan workers: con %d, la sala %d del pico esperaría en cola. Sube BINGO_DRAW_WORKERS a %d.', $configured, $configured + 1, $recommended));

            return self::FAILURE;
        }

        $this->info('Los workers configurados cubren el pico previsto.');

        return self::SUCCESS;
    }

    /**
     * Barrido por eventos: el máximo de intervalos abiertos a la vez.
     *
     * @param array<int, array{room: string, start: int, end: int, mb: float}> $slots
     *
     * @return array{0: int, 1: int, 2: array<int, string>, 3: float} pico, instante, salas y MB del momento más cargado
     */
    private function peak(array $slots) : array
    {
        $events = [];
        foreach ($slots as $i => $slot) {
            $events[] = [$slot['start'], 1, $i];
            $events[] = [$slot['end'], -1, $i];
        }
        // A igual instante, primero se cierran (-1) y luego se abren (+1): una ronda que acaba justo cuando otra empieza no se solapa.
        usort($events, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $open = [];
        $peak = 0;
        $peakAt = 0;
        $peakRooms = [];
        $peakMb = 0.0;
        foreach ($events as [$at, $delta, $index]) {
            if ($delta > 0) {
                $open[$index] = true;
            } else {
                unset($open[$index]);
            }
            $mb = array_sum(array_map(fn ($i) => $slots[$i]['mb'], array_keys($open)));
            $peakMb = max($peakMb, $mb);
            if (count($open) > $peak) {
                $peak = count($open);
                $peakAt = $at;
                $peakRooms = array_values(array_unique(array_map(fn ($i) => $slots[$i]['room'], array_keys($open))));
            }
        }

        return [$peak, $peakAt, $peakRooms, $peakMb];
    }
}
