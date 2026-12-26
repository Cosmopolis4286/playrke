<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Events\BingoPresenterUpdated;
use App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException;
use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Services\Room\BingoRoomAuditLogger;
use App\Domains\Games\Bingo\ValueObjects\BingoLiveStream;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Bingo en vivo con presentador (draw_pacing = HOST).
 *
 * El presentador marca el RITMO del sorteo y, si sortea a mano (bolillero
 * físico), también el RESULTADO: introduce cada bola, que el servidor valida,
 * audita (quién y cuándo) y emite a todos a la vez. Sin bola manual, la elige el
 * servidor con CSPRNG (BingoDrawService::drawNextChip). La detección de ganadores, los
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

    /** Marca: el presentador no respondió y la sala corre en automático. */
    public static function autoKey(string $roomId) : string
    {
        return "bingo:host:auto:{$roomId}";
    }

    public static function nextKey(string $roomId) : string
    {
        return "bingo:host:next:{$roomId}";
    }

    public static function pausedKey(string $roomId) : string
    {
        return "bingo:host:paused:{$roomId}";
    }

    /** Señal "deshacer la última bola": la consume el worker de sorteo. */
    public static function undoKey(string $roomId) : string
    {
        return "bingo:host:undo:{$roomId}";
    }

    public function __construct(private readonly BingoRoomAuditLogger $auditLogger)
    {
    }

    /** Aviso de texto a los jugadores (no afecta al sorteo). */
    public function announce(User $user, BingoRoom $room, string $message) : array
    {
        $this->assertCanDrive($user, $room);

        $message = trim(mb_substr(strip_tags($message), 0, 140));

        if ($message !== '') {
            $this->broadcast($room, $this->isPaused($room) ? 'paused' : 'live', $message);
            $this->auditSafely($room, BingoRoomAuditLogger::EVENT_PRESENTER_ANNOUNCE, 'Aviso del presentador: ' . $message, $user);
        }

        return $this->state($room);
    }

    public function canPresent(User $user, BingoRoom $room) : bool
    {
        return (string) $user->id === $this->presenterId($room)
            || $user->hasRole(['admin', 'superadmin']);
    }

    public function isHostPaced(BingoRoom $room) : bool
    {
        $config = $room->relationLoaded('config') ? $room->config : $room->load('config')->config;

        return ($config?->draw_pacing ?? self::PACING_AUTO) === self::PACING_HOST;
    }

    public function isPaused(BingoRoom $room) : bool
    {
        return Cache::has(self::pausedKey((string) $room->id));
    }

    public function pause(User $user, BingoRoom $room) : array
    {
        $this->assertCanDrive($user, $room);

        // Solo cuenta (y audita) la pausa que realmente cambia el estado.
        $wasPaused = $this->isPaused($room);

        Cache::put(self::pausedKey((string) $room->id), 1, now()->addSeconds(self::STATE_TTL_SECONDS));
        Cache::forget(self::nextKey((string) $room->id));
        $this->broadcast($room, 'paused');

        if (! $wasPaused) {
            $this->auditSafely($room, BingoRoomAuditLogger::EVENT_PRESENTER_PAUSED, 'Sorteo en pausa por el presentador', $user);
        }

        return $this->state($room);
    }

    /** Quién presenta: el anfitrión de la sala o, si no hay, su creador. */
    public function presenterId(BingoRoom $room) : ?string
    {
        $config = $room->relationLoaded('config') ? $room->config : $room->load('config')->config;
        $id = $config?->host_user_id ?: $config?->creator_user_id ?: $room->creator_user_id;

        return $id ? (string) $id : null;
    }

    /**
     * Da la siguiente bola. Con $chip es la que el presentador sorteó a mano
     * (bolillero físico, etc.): se valida (rango de la variante, no repetida) y
     * queda en la auditoría de la sala con quién la cantó. Sin $chip la elige el
     * sistema con CSPRNG. El worker la persiste y la emite a todos.
     */
    public function requestNext(User $user, BingoRoom $room, ?int $chip = null) : array
    {
        $this->assertCanDrive($user, $room);

        if ($this->isPaused($room)) {
            throw BingoRoomException::presenterPaused();
        }

        $roomId = (string) $room->id;

        if ($chip !== null) {
            $room->loadMissing('config');
            $totalChips = BingoVariant::totalChips($room->config?->game_variant ?? BingoVariant::BINGO_75);

            if ($chip < 1 || $chip > $totalChips) {
                throw BingoRoomException::presenterInvalidBall();
            }

            if (in_array($chip, $this->state($room)['drawn'], true)) {
                throw BingoRoomException::presenterBallAlreadyDrawn();
            }

            // Un solo pedido pendiente: no se encolan dos bolas a mano.
            if (Cache::has(self::nextKey($roomId))) {
                throw BingoRoomException::presenterBallPending();
            }

            $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_PRESENTER_BALL, 'presenter', "Bola {$chip} sorteada a mano por el presentador", ['chip' => $chip], (string) $user->id);
        }

        Cache::forget(self::autoKey($roomId));
        Cache::put(self::nextKey($roomId), ['chip' => $chip], now()->addMinutes(10));

        return $this->state($room);
    }

    /**
     * Deshace la última bola (el presentador se equivocó al cantarla). Solo si la
     * ronda aún no tiene ganador: con premios ya repartidos no hay vuelta atrás.
     * El worker la ejecuta entre bolas (borra la bola, avisa a los clientes y
     * deja repetirla o dar otra) y deja constancia en la auditoría con quién la pidió.
     */
    public function requestUndo(User $user, BingoRoom $room) : array
    {
        $this->assertCanDrive($user, $room);

        $state = $this->state($room);
        $round = BingoRound::where('room_id', (string) $room->id)->whereIn('status', ['ACTIVE', 'IN_PROGRESS'])->orderBy('round')->first();

        if ($state['total'] < 1 || ! $round
            || \App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize::where('round_id', (string) $round->id)->exists()) {
            throw BingoRoomException::presenterNothingToUndo();
        }

        // Una bola pendiente por emitir se descarta: deshacer manda sobre ella.
        Cache::forget(self::nextKey((string) $room->id));
        Cache::put(self::undoKey((string) $room->id), ['by' => (string) $user->id], now()->addSeconds(60));

        return $state;
    }

    public function resume(User $user, BingoRoom $room) : array
    {
        $this->assertCanDrive($user, $room);

        $wasPaused = $this->isPaused($room);

        Cache::forget(self::pausedKey((string) $room->id));
        $this->broadcast($room, 'live');

        if ($wasPaused) {
            $this->auditSafely($room, BingoRoomAuditLogger::EVENT_PRESENTER_RESUMED, 'Sorteo reanudado por el presentador', $user);
        }

        return $this->state($room);
    }

    /**
     * Cambia (o quita, con null/vacío) la transmisión en vivo de la sala. Solo
     * enlaces de YouTube/Twitch/Vimeo (BingoLiveStream); los jugadores la ven
     * incrustada al instante.
     */
    public function setStream(User $user, BingoRoom $room, ?string $url) : array
    {
        $this->assertCanDrive($user, $room);

        $canonical = null;
        if (trim((string) $url) !== '') {
            $canonical = BingoLiveStream::canonical($url);

            if ($canonical === null) {
                throw BingoRoomException::presenterInvalidStream();
            }
        }

        $room->loadMissing('config');
        $room->config?->update(['live_stream_url' => $canonical]);

        $this->broadcast($room, $this->isPaused($room) ? 'paused' : 'live', null, BingoLiveStream::embedUrl($canonical, BingoLiveStream::parentHost()) ?? '');

        return $this->state($room);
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

        $room->loadMissing(['status', 'config']);

        return [
            'host_paced' => $this->isHostPaced($room),
            'paused' => $this->isPaused($room),
            'waiting' => Cache::has(self::nextKey($roomId)) === false && $round?->status === 'IN_PROGRESS',
            'drawn' => $drawn,
            'total' => count($drawn),
            'last' => $drawn !== [] ? end($drawn) : null,
            'status' => $room->status?->code,
            'stream_url' => $room->config?->live_stream_url,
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

    /** La auditoría (métricas En Vivo) nunca debe romper el control del presentador. */
    private function auditSafely(BingoRoom $room, string $event, string $description, User $user) : void
    {
        try {
            $this->auditLogger->log($room, $event, 'presenter', $description, [], (string) $user->id);
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[BingoPresenterService] No se pudo auditar ' . $event, ['room_id' => (string) $room->id, 'error' => $e->getMessage()]);
        }
    }

    private function broadcast(BingoRoom $room, string $status, ?string $message = null, ?string $stream = null) : void
    {
        try {
            broadcast(new BingoPresenterUpdated((int) $room->id, $status, $message, $stream));
        } catch (Throwable $e) {
            // Informativo: un fallo de websocket no debe romper el control del presentador.
            report($e);
        }
    }
}
