<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Models\Games\Common\Utils\GameStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ritmo del sorteo: intervalo entre fichas, sala dirigida por presentador (espera de su señal, bola a mano, deshacer)
 * y cancelación en vivo. Extraído de BingoDrawService para que el motor no mezcle el ritmo con el reparto de premios.
 */
final class BingoDrawPacing
{
    /** Valor que awaitHostSignal() devuelve cuando el presentador pidió deshacer la última bola. */
    public const HOST_UNDO = -1;
    // En local se usa config('bingo.dev_chip_interval_seconds') si no hay time_chip en la config.
    private const CHIP_INTERVAL_DEV = 3;

    private const CHIP_INTERVAL_SECONDS = 5; // fallback si time_chip no está configurado

    /** Quién pidió deshacer la bola (la deja awaitHostSignal para auditar en undoLastChip). */
    private ?string $pendingUndoBy = null;

    public function __construct(private readonly BingoDrawHeartbeat $heartbeat)
    {
    }

    /**
     * Sala en vivo: espera la señal "siguiente bola" del presentador en vez de
     * dormir time_chip segundos. Devuelve la bola que el presentador sorteó a
     * mano (null = la elige el sistema). Respeta la pausa, descarta pulsaciones durante
     * el mínimo entre bolas (doble clic) y, si el presentador desaparece
     * (host_idle_auto_seconds), retoma el ritmo automático para no colgar el
     * worker. Renueva el latido mientras espera y sale si la sala se cancela.
     */
    public function awaitHostSignal(BingoRoom $room, bool $first = false) : ?int
    {
        $roomId = (string) $room->id;
        $gap = (int) config('bingo.host_min_gap_seconds', 2);

        // El presentador ya no respondía: la sala sigue en automático hasta que
        // vuelva a pedir una bola (requestNext limpia esta marca).
        if (Cache::has(BingoPresenterService::autoKey($roomId))) {
            if (! Cache::has(BingoPresenterService::nextKey($roomId))) {
                $auto = $this->resolveChipInterval($room);
                if ($auto > 0) {
                    sleep($auto);
                }

                return null;
            }
            Cache::forget(BingoPresenterService::autoKey($roomId));
        }

        if (! $first && $gap > 0) {
            sleep($gap);
        }
        // Pulsaciones durante la bola anterior / el mínimo: no cuentan. La
        // señal previa a la primera bola sí vale (el presentador puede adelantarse).
        if (! $first) {
            Cache::forget(BingoPresenterService::nextKey($roomId));
        }

        $idleLimit = (int) config('bingo.host_idle_auto_seconds', 0);
        $deadline = $idleLimit > 0 ? microtime(true) + $idleLimit : null;

        while (true) {
            $this->heartbeat->beat($roomId);

            if ($this->roomWasCancelled($roomId)) {
                return null;
            }

            // Deshacer la última bola vale incluso en pausa. Antes de la primera bola no hay nada que deshacer.
            if (is_array($undo = Cache::pull(BingoPresenterService::undoKey($roomId)))) {
                if (! $first) {
                    $this->pendingUndoBy = isset($undo['by']) ? (string) $undo['by'] : null;

                    return self::HOST_UNDO;
                }
            }

            if (Cache::has(BingoPresenterService::pausedKey($roomId))) {
                // En pausa no corre el reloj de inactividad.
                $deadline = $idleLimit > 0 ? microtime(true) + $idleLimit : null;
            } elseif (is_array($signal = Cache::pull(BingoPresenterService::nextKey($roomId)))) {
                // ['chip' => n] = bola sorteada a mano por el presentador; ['chip' => null] = la elige el sistema.
                return isset($signal['chip']) ? (int) $signal['chip'] : null;
            } elseif ($deadline !== null && microtime(true) >= $deadline) {
                Cache::put(BingoPresenterService::autoKey($roomId), 1, now()->addDay());
                Log::warning('[BingoDrawService] El presentador no respondió — se retoma el ritmo automático', ['room_id' => $roomId]);

                try {
                    broadcast(new \App\Domains\Games\Bingo\Events\BingoPresenterUpdated((int) $roomId, 'auto', null));
                } catch (Throwable $e) {
                    report($e);
                }

                return null;
            }

            usleep(300_000);
        }
    }

    public function isHostPaced(BingoRoom $room) : bool
    {
        return ($room->config?->draw_pacing ?? BingoPresenterService::PACING_AUTO) === BingoPresenterService::PACING_HOST;
    }

    /**
     * Intervalo efectivo entre bolas, compartido por el TTL del lock y el loop.
     */
    public function resolveChipInterval(BingoRoom $room) : int
    {
        $configInterval = (int) ($room->config?->time_chip ?? 0);

        return $configInterval > 0
            ? $configInterval
            : (app()->environment('local')
                ? (int) config('bingo.dev_chip_interval_seconds', self::CHIP_INTERVAL_DEV)
                : self::CHIP_INTERVAL_SECONDS);
    }

    /**
     * Bola sorteada a mano por el presentador: solo vale si está en rango y no
     * salió ya (defensa en profundidad: BingoPresenterService ya lo valida al
     * recibirla). Si no vale, se cae a la elección del sistema y se deja log.
     *
     * @param int[] $drawn
     */
    public function resolveHostChip(?int $chip, int $totalChips, array $drawn, string $roomId) : ?int
    {
        if ($chip === null) {
            return null;
        }

        if ($chip < 1 || $chip > $totalChips || in_array($chip, $drawn, true)) {
            Log::error('[BingoDrawService] Bola manual del presentador inválida — la elige el sistema', [
                'room_id' => $roomId,
                'chip' => $chip,
            ]);

            return null;
        }

        return $chip;
    }

    public function roomWasCancelled(string $roomId) : bool
    {
        $cancelledId = GameStatus::codeToId('CANCELLED');

        return $cancelledId !== null
            && (string) BingoRoom::whereKey($roomId)->value('status_id') === (string) $cancelledId;
    }

    /** Quién pidió deshacer la última bola; se consume al leerlo. */
    public function takeUndoBy() : ?string
    {
        $by = $this->pendingUndoBy;
        $this->pendingUndoBy = null;

        return $by;
    }
}
