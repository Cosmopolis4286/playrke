<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Events\BingoPresenterUpdated;
use App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException;
use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Bingo en vivo con presentador (draw_pacing = HOST).
 *
 * El presentador marca el RITMO del sorteo, nunca el RESULTADO: cada bola la
 * sigue eligiendo el servidor con CSPRNG en el momento de pedirla
 * (BingoDrawService::drawNextChip). El presentador la ve a la vez que los
 * jugadores —en el mismo broadcast— y la canta. La detección de ganadores, los
 * pagos y el cierre son exactamente los del sorteo automático.
 *
 * La comunicación con el worker de sorteo (bingo-draw) es por cache: el
 * presentador deja una señal "siguiente" que el worker consume.
 */
class BingoPresenterService
{
    public const PACING_AUTO = 'AUTO';
    public const PACING_HOST = 'HOST';

    private const STATE_TTL_SECONDS = 86400;

    public static function nextKey(string $roomId) : string
    {
        return "bingo:host:next:{$roomId}";
    }

    /** Marca: el presentador no respondió y la sala corre en automático. */
    public static function autoKey(string $roomId) : string
    {
        return "bingo:host:auto:{$roomId}";
    }

    public static function pausedKey(string $roomId) : string
    {
        return "bingo:host:paused:{$roomId}";
    }

    /** Quién presenta: el anfitrión de la sala o, si no hay, su creador. */
    public function presenterId(BingoRoom $room) : ?string
    {
        $config = $room->relationLoaded('config') ? $room->config : $room->load('config')->config;
        $id = $config?->host_user_id ?: $config?->creator_user_id ?: $room->creator_user_id;

        return $id ? (string) $id : null;
    }

    public function isHostPaced(BingoRoom $room) : bool
    {
        $config = $room->relationLoaded('config') ? $room->config : $room->load('config')->config;

        return ($config?->draw_pacing ?? self::PACING_AUTO) === self::PACING_HOST;
    }

    public function canPresent(User $user, BingoRoom $room) : bool
    {
        return (string) $user->id === $this->presenterId($room)
            || $user->hasRole(['admin', 'superadmin']);
    }

    /** Pide la siguiente bola (el worker la elige y la emite). */
    public function requestNext(User $user, BingoRoom $room) : array
    {
        $this->assertCanDrive($user, $room);

        if ($this->isPaused($room)) {
            throw BingoRoomException::presenterPaused();
        }

        Cache::forget(self::autoKey((string) $room->id));
        Cache::put(self::nextKey((string) $room->id), 1, now()->addMinutes(10));

        return $this->state($room);
    }

    public function pause(User $user, BingoRoom $room) : array
    {
        $this->assertCanDrive($user, $room);

        Cache::put(self::pausedKey((string) $room->id), 1, now()->addSeconds(self::STATE_TTL_SECONDS));
        Cache::forget(self::nextKey((string) $room->id));
        $this->broadcast($room, 'paused');

        return $this->state($room);
    }

    public function resume(User $user, BingoRoom $room) : array
    {
        $this->assertCanDrive($user, $room);

        Cache::forget(self::pausedKey((string) $room->id));
        $this->broadcast($room, 'live');

        return $this->state($room);
    }

    /** Aviso de texto a los jugadores (no afecta al sorteo). */
    public function announce(User $user, BingoRoom $room, string $message) : array
    {
        $this->assertCanDrive($user, $room);

        $message = trim(mb_substr(strip_tags($message), 0, 140));

        if ($message !== '') {
            $this->broadcast($room, $this->isPaused($room) ? 'paused' : 'live', $message);
        }

        return $this->state($room);
    }

    public function isPaused(BingoRoom $room) : bool
    {
        return Cache::has(self::pausedKey((string) $room->id));
    }

    /**
     * Estado para la consola del presentador.
     *
     * @return array{host_paced: bool, paused: bool, waiting: bool, drawn: int[], total: int, last: ?int, status: ?string}
     */
    public function state(BingoRoom $room) : array
    {
        $roomId = (string) $room->id;
        $round = BingoRound::where('room_id', $roomId)->whereIn('status', ['ACTIVE', 'IN_PROGRESS'])->orderBy('round')->first();

        $drawn = $round
            ? BingoDraw::where('room_id', $roomId)->where('round_id', (string) $round->id)
                ->orderBy('time')->orderBy('created_at')->orderBy('id')->pluck('chip')->map(fn ($c) => (int) $c)->all()
            : [];

        $room->loadMissing('status');

        return [
            'host_paced' => $this->isHostPaced($room),
            'paused' => $this->isPaused($room),
            'waiting' => Cache::has(self::nextKey($roomId)) === false && $round?->status === 'IN_PROGRESS',
            'drawn' => $drawn,
            'total' => count($drawn),
            'last' => $drawn !== [] ? end($drawn) : null,
            'status' => $room->status?->code,
        ];
    }

    private function assertCanDrive(User $user, BingoRoom $room) : void
    {
        if (! $this->canPresent($user, $room)) {
            throw BingoRoomException::notPresenter();
        }

        if (! $this->isHostPaced($room)) {
            throw BingoRoomException::notHostPaced();
        }

        $room->loadMissing('status');

        if (! in_array($room->status?->code, ['ACTIVE', 'IN_PROGRESS'], true)) {
            throw BingoRoomException::presenterRoomNotLive();
        }
    }

    private function broadcast(BingoRoom $room, string $status, ?string $message = null) : void
    {
        try {
            broadcast(new BingoPresenterUpdated((int) $room->id, $status, $message));
        } catch (\Throwable $e) {
            // Informativo: un fallo de websocket no debe romper el control del presentador.
            report($e);
        }
    }
}
