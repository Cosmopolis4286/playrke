<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\RoomServiceInterface;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Wallet\Services\WalletService;
use App\Models\Currency;
use App\Models\User;
use App\Services\ExchangeRate\CurrencyExchangeRateService;
use App\Services\Games\ResponsibleGamingService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Arma y arranca la mesa de Trivia PvP de un grupo ya emparejado: valida a cada jugador, crea la sala privada con pozo
 * (entrada × jugadores − comisión), los inscribe cobrando la entrada y empieza la partida. Si algo falla antes de
 * empezar, reembolsa lo cobrado, marca el ticket culpable como fallido y devuelve a los demás a la búsqueda.
 */
final class TriviaPvpTableService
{
    public function __construct(
        private readonly RoomServiceInterface $rooms,
        private readonly JoinRoomAction $join,
        private readonly StartGameAction $start,
        private readonly TriviaRoomRefundService $refunds,
        private readonly TriviaPvpOptions $options,
        private readonly WalletService $wallets,
        private readonly CurrencyExchangeRateService $exchangeRates,
    ) {
    }

    /**
     * @param array<int, object> $tickets filas de trivia_pvp_tickets ya reclamadas (status = matching), de un mismo bucket
     *
     * @return bool true si la partida empezó
     */
    public function play(array $tickets) : bool
    {
        $first = $tickets[0];
        $size = count($tickets);
        $entry = (float) $first->entry_fee;
        $currencyId = (string) $first->currency_id;
        $ids = array_map(fn ($t) => (string) $t->id, $tickets);

        // 1. Cada jugador debe poder pagar AHORA (saldo, billetera, límites).
        foreach ($tickets as $t) {
            $reason = $this->preflight((string) $t->user_id, $currencyId, $entry);
            if ($reason !== null) {
                $this->fail((string) $t->id, $reason);
                $this->release(array_values(array_diff($ids, [(string) $t->id])));

                return false;
            }
        }

        // 2. Sala privada con pozo, creada por el sistema.
        try {
            $room = $this->createRoom($currencyId, $entry, $size, $first->challenge_code !== null);
        } catch (Throwable $e) {
            Log::error('[TriviaPvp] No se pudo crear la sala', ['error' => $e->getMessage()]);
            $this->release($ids);

            return false;
        }
        $roomId = (string) $room->roomId;
        $this->db()->table('trivia_pvp_tickets')->whereIn('id', $ids)->update(['room_id' => $roomId]);

        // 3. Inscribir (cobra la entrada). Un fallo deshace todo: reembolso de lo ya cobrado.
        $users = User::query()->whereIn('id', array_map(fn ($t) => (string) $t->user_id, $tickets))->get(['id', 'username'])->keyBy(fn ($u) => (string) $u->id);
        $playerIds = [];

        foreach ($tickets as $t) {
            $userId = (string) $t->user_id;

            try {
                $this->join->execute($roomId, $userId, TriviaPlayerName::forUser($users->get($userId) ?? (object) []));
                $playerIds[] = $userId;
            } catch (Throwable $e) {
                $this->abortTable($roomId, $e->getMessage());
                $this->fail((string) $t->id, str_contains($e->getMessage(), 'insuficiente') ? 'insufficient_funds' : 'start_failed');
                $this->release(array_values(array_diff($ids, [(string) $t->id])));
                Log::warning('[TriviaPvp] Falló la inscripción; mesa deshecha', ['room_id' => $roomId, 'user_id' => $userId, 'error' => $e->getMessage()]);

                return false;
            }
        }

        // 4. Empezar. Sin preguntas suficientes StartGameAction ya reembolsa y cancela la sala.
        try {
            $state = $this->start->execute($roomId, null, $playerIds);
        } catch (Throwable $e) {
            $this->abortTable($roomId, $e->getMessage());
            foreach ($ids as $id) {
                $this->fail($id, 'start_failed');
            }
            Log::error('[TriviaPvp] La partida no pudo empezar', ['room_id' => $roomId, 'error' => $e->getMessage()]);

            return false;
        }

        $this->db()->table('trivia_pvp_tickets')->whereIn('id', $ids)->update([
            'status' => 'matched',
            'game_id' => (string) $state->gameId,
            'matched_at' => now(),
        ]);

        $this->notifyMatched($tickets, (string) $state->gameId);

        return true;
    }

    /**
     * Rescata mesas que se quedaron a medias (el proceso murió después de cobrar o de crear la sala). Una sala que no llegó
     * a empezar se cancela con reembolso y sus tickets fallan; una que sí empezó deja sus tickets como emparejados.
     * Idempotente: el reembolso lo es. Devuelve cuántas mesas se resolvieron.
     */
    public function recoverStuck(int $olderThanSeconds = 180) : int
    {
        $rows = $this->db()->table('trivia_pvp_tickets')
            ->where('status', 'matching')->whereNotNull('room_id')
            ->whereRaw('COALESCE(claimed_at, created_at) < ?', [now()->subSeconds($olderThanSeconds)])
            ->get(['id', 'room_id'])->groupBy('room_id');

        foreach ($rows as $roomId => $tickets) {
            $ids = $tickets->pluck('id')->map(fn ($id) => (string) $id)->all();
            $room = TriviaRoom::query()->find((string) $roomId);
            $gameId = $room ? $this->db()->table('trivia_games')->where('room_id', (string) $roomId)->orderByDesc('created_at')->value('id') : null;

            if ($room && $gameId !== null && ! in_array($room->status, ['waiting', 'cancelling', 'cancelled'], true)) {
                $this->db()->table('trivia_pvp_tickets')->whereIn('id', $ids)->update(['status' => 'matched', 'game_id' => (string) $gameId, 'matched_at' => now()]);

                continue;
            }

            $this->abortTable((string) $roomId, 'mesa atascada');
            $this->db()->table('trivia_pvp_tickets')->whereIn('id', $ids)->update(['status' => 'failed', 'fail_reason' => 'start_failed', 'closed_at' => now()]);
            Log::warning('[TriviaPvp] Mesa atascada deshecha con reembolso', ['room_id' => (string) $roomId, 'tickets' => count($ids)]);
        }

        return $rows->count();
    }

    /** Cancela la sala y reembolsa a quien ya hubiera pagado. Nunca lanza. */
    private function abortTable(string $roomId, string $why) : void
    {
        try {
            $room = TriviaRoom::query()->find($roomId);
            if ($room && in_array($room->status, ['waiting', 'cancelling'], true)) {
                $this->refunds->cancelWithRefund($room, 'La mesa de Trivia PvP no pudo armarse. Se te reembolsó tu entrada.');
            }
        } catch (Throwable $e) {
            // Queda en 'cancelling': trivia:cancel-stale-rooms reintenta los reembolsos idempotentes.
            Log::critical('[TriviaPvp] No se pudo reembolsar una mesa deshecha', ['room_id' => $roomId, 'why' => $why, 'error' => $e->getMessage()]);
        }
    }

    private function createRoom(string $currencyId, float $entry, int $size, bool $challenge = false) : \App\Domains\Games\Trivia\DTOs\RoomDTO
    {
        $symbol = (string) (Currency::query()->whereKey($currencyId)->value('symbol') ?? '');
        $split = $this->options->payoutSplit($size);

        return $this->rooms->createRoom([
            'title' => ($challenge ? 'Reto' : 'PvP') . " {$size} jugadores · {$symbol}" . rtrim(rtrim(number_format($entry, 2, '.', ''), '0'), '.'),
            'host_id' => (string) config('trivia.pvp.system_host_id', '0'),
            'visibility' => TriviaRoom::VISIBILITY_PRIVATE,
            'max_players' => $size,
            'question_count' => $this->options->questions(),
            'time_per_question' => $this->options->secondsPerQuestion(),
            'entry_fee' => $entry,
            'entry_currency_id' => $currencyId,
            'prize_currency_id' => $currencyId,
            'prize_model' => 'pool',
            'prize_type' => 'accumulated',
            'platform_rake_percent' => $this->options->rakePercent(),
            'prize_payouts' => $split,
            'settings' => ['pvp' => true, 'pvp_size' => $size] + ($challenge ? ['pvp_challenge' => true] : []),
        ]);
    }

    private function db() : \Illuminate\Database\Connection
    {
        return DB::connection('pgsql_trivia');
    }

    private function fail(string $ticketId, string $reason) : void
    {
        $this->db()->table('trivia_pvp_tickets')->where('id', $ticketId)->update(['status' => 'failed', 'fail_reason' => $reason, 'closed_at' => now()]);
    }

    /** Avisa a cada jugador (campana/push): quien cerró la pantalla de búsqueda se entera de que ya le cobraron y la partida empezó. */
    private function notifyMatched(array $tickets, string $gameId) : void
    {
        foreach ($tickets as $t) {
            try {
                app(NotificationService::class)->createTriviaPvpMatchedNotification((string) $t->user_id, $gameId, count($tickets));
            } catch (Throwable $e) {
                Log::warning('[TriviaPvp] No se pudo avisar de la mesa lista', ['user_id' => (string) $t->user_id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** ¿Puede pagar la entrada ahora? Devuelve el motivo si no. */
    private function preflight(string $userId, string $currencyId, float $entry) : ?string
    {
        $wallet = $this->wallets->findActiveWallet($userId, $currencyId);
        if (! $wallet) {
            return 'no_wallet';
        }
        if ($wallet->getPlayableBalance() + 0.00000001 < $entry) {
            return 'insufficient_funds';
        }

        try {
            $usd = round($entry / max($this->exchangeRates->getActiveRate($currencyId), 0.0001), 4);
            if (app(ResponsibleGamingService::class)->violation($userId, $usd) !== null) {
                return 'limit_exceeded';
            }
        } catch (Throwable) {
            // sin tasa: JoinRoomAction vuelve a validar al cobrar
        }

        return null;
    }

    /** Devuelve tickets reclamados a la búsqueda (siguen vigentes hasta su vencimiento). */
    private function release(array $ids) : void
    {
        if ($ids !== []) {
            $this->db()->table('trivia_pvp_tickets')->whereIn('id', $ids)->where('status', 'matching')->update(['status' => 'searching', 'room_id' => null, 'claimed_at' => null]);
        }
    }
}
