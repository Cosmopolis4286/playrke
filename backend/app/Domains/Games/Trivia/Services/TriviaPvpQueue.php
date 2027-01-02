<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaSkillRating;
use App\Models\BaseModel;
use App\Services\ExchangeRate\CurrencyExchangeRateService;
use App\Services\Games\ResponsibleGamingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ciclo de vida del ticket de búsqueda de Trivia PvP: buscar, cancelar, consultar el estado, vencer y limpiar. No cobra
 * nada: la entrada se cobra al emparejar (TriviaPvpTableService), así que cancelar o vencer nunca mueve dinero.
 */
final class TriviaPvpQueue
{
    /** Motivos que el jugador ve cuando su búsqueda no prospera. */
    public const FAIL_REASONS = [
        'insufficient_funds' => 'No tenías saldo suficiente cuando se armó la mesa.',
        'limit_exceeded' => 'La entrada superaba tu límite de gasto o tu autoexclusión.',
        'no_wallet' => 'No tienes una billetera activa en la moneda de la entrada.',
        'start_failed' => 'La mesa no pudo empezar; no se cobró nada.',
    ];

    public function __construct(
        private readonly TriviaPvpOptions $options,
        private readonly CurrencyExchangeRateService $exchangeRates,
    ) {
    }

    /**
     * Cancela la búsqueda abierta del jugador. true si había una. Si quien cancela es quien creó un reto por código
     * (su ticket es el más antiguo del código), el reto se cierra para todos.
     */
    public function cancel(string $userId) : bool
    {
        $db = $this->db();
        $ticket = $db->table('trivia_pvp_tickets')->where('user_id', $userId)->where('status', 'searching')->first(['id', 'challenge_code']);
        if (! $ticket) {
            return false;
        }

        $db->table('trivia_pvp_tickets')->where('id', $ticket->id)->where('status', 'searching')->update(['status' => 'cancelled', 'closed_at' => now()]);

        if ($ticket->challenge_code !== null) {
            $host = $db->table('trivia_pvp_tickets')->where('challenge_code', $ticket->challenge_code)->orderBy('created_at')->orderBy('id')->value('id');
            if ((string) $host === (string) $ticket->id) {
                $db->table('trivia_pvp_tickets')->where('challenge_code', $ticket->challenge_code)->where('status', 'searching')->update(['status' => 'cancelled', 'closed_at' => now()]);
            }
        }

        return true;
    }

    /**
     * Crea un reto por código: el jugador queda esperando y comparte el código; los amigos que lo escriben entran en la
     * misma mesa (misma moneda, entrada y tamaño) y se juega cuando están todos.
     *
     * @return array{ok: true, ticket_id: string, code: string}|array{ok: false, code: string, message: string}
     */
    public function createChallenge(string $userId, string $currencyId, float $entry, int $size, ?string $ipHash, ?string $clientId) : array
    {
        $code = $this->newChallengeCode();
        $expires = now()->addSeconds(max(30, (int) config('trivia.pvp.challenge_timeout_seconds', 300)));
        $result = $this->place($userId, $currencyId, $entry, $size, $ipHash, $clientId, $code, $expires);

        return $result['ok'] ? $result + ['code' => $code] : $result;
    }

    /**
     * Pone al jugador a buscar mesa. Devuelve el ticket o un error de negocio (code + mensaje).
     *
     * @return array{ok: true, ticket_id: string}|array{ok: false, code: string, message: string}
     */
    public function enqueue(string $userId, string $currencyId, float $entry, int $size, ?string $ipHash, ?string $clientId) : array
    {
        return $this->place($userId, $currencyId, $entry, $size, $ipHash, $clientId, null, null);
    }

    /** Vence las búsquedas que pasaron su plazo sin mesa. Devuelve cuántas. */
    public function expireStale() : int
    {
        return $this->db()->table('trivia_pvp_tickets')
            ->where('status', 'searching')->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'closed_at' => now()]);
    }

    /**
     * Entra a un reto por su código.
     *
     * @return array{ok: true, ticket_id: string, code: string}|array{ok: false, code: string, message: string}
     */
    public function joinChallenge(string $userId, string $code, ?string $ipHash, ?string $clientId) : array
    {
        $code = strtoupper(trim($code));
        $db = $this->db();
        $head = $db->table('trivia_pvp_tickets')->where('challenge_code', $code)->where('status', 'searching')->where('expires_at', '>', now())
            ->orderBy('created_at')->orderBy('id')->first();
        if (! $head) {
            return $this->error('challenge_not_found', 'Ese reto no existe o ya terminó.');
        }

        if ((string) $head->user_id === $userId) {
            return $this->error('own_challenge', 'Ese reto es tuyo: comparte el código con tus amigos.');
        }

        $joined = (int) $db->table('trivia_pvp_tickets')->where('challenge_code', $code)->where('status', 'searching')->count();
        if ($joined >= (int) $head->size) {
            return $this->error('challenge_full', 'Ese reto ya está completo.');
        }

        $result = $this->place($userId, (string) $head->currency_id, (float) $head->entry_fee, (int) $head->size, $ipHash, $clientId, $code, \Illuminate\Support\Carbon::parse($head->expires_at));

        return $result['ok'] ? $result + ['code' => $code] : $result;
    }

    /** Borra los tickets cerrados más antiguos que la retención. */
    public function prune() : int
    {
        $days = (int) config('trivia.pvp.retention_days', 90);
        if ($days <= 0) {
            return 0;
        }

        return $this->db()->table('trivia_pvp_tickets')->whereNotIn('status', ['searching', 'matching'])->where('created_at', '<', now()->subDays($days))->delete();
    }

    /**
     * Un ticket 'matching' que lleva demasiado (el proceso murió a mitad de armar la mesa) vuelve a 'searching' si aún
     * no venció; nunca se cobró sin dejar room_id, y si lo tiene el reembolso lo resuelve cancelWithRefund.
     */
    public function releaseStuckMatching(int $olderThanSeconds = 120) : int
    {
        return $this->db()->table('trivia_pvp_tickets')
            ->where('status', 'matching')->whereNull('room_id')
            ->whereRaw('COALESCE(claimed_at, created_at) < ?', [now()->subSeconds($olderThanSeconds)])
            ->update(['status' => 'searching', 'claimed_at' => null]);
    }

    /**
     * Estado de la búsqueda del jugador: el ticket abierto o, si acaba de emparejar/fallar, ese resultado.
     *
     * @return array<string, mixed>|null
     */
    public function statusFor(string $userId) : ?array
    {
        $t = $this->db()->table('trivia_pvp_tickets')
            ->where('user_id', $userId)
            ->where(function($q) {
                $q->whereIn('status', ['searching', 'matching'])
                    ->orWhere('created_at', '>=', now()->subMinutes(5));
            })
            ->orderByRaw("CASE WHEN status IN ('searching','matching') THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->first();

        if (! $t) {
            return null;
        }

        return [
            'status' => $t->status,
            'size' => (int) $t->size,
            'entry' => (float) $t->entry_fee,
            'currency_id' => (string) $t->currency_id,
            'waited_seconds' => max(0, (int) now()->diffInSeconds($t->created_at, true)),
            'seconds_left' => max(0, (int) now()->diffInSeconds($t->expires_at, false)),
            'game_id' => $t->game_id,
            'fail_reason' => $t->fail_reason,
            'message' => $t->fail_reason ? (self::FAIL_REASONS[$t->fail_reason] ?? null) : null,
            'challenge_code' => $t->challenge_code,
            'joined' => $t->challenge_code !== null && $t->status === 'searching'
                ? (int) $this->db()->table('trivia_pvp_tickets')->where('challenge_code', $t->challenge_code)->where('status', 'searching')->count()
                : null,
        ];
    }

    private function db() : \Illuminate\Database\Connection
    {
        return DB::connection('pgsql_trivia');
    }

    /** @return array{ok: false, code: string, message: string} */
    private function error(string $code, string $message) : array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }

    /** Código corto sin caracteres ambiguos (sin 0/O ni 1/I) que no coincide con un reto abierto. */
    private function newChallengeCode() : string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while ($this->db()->table('trivia_pvp_tickets')->where('challenge_code', $code)->whereIn('status', ['searching', 'matching'])->exists());

        return $code;
    }

    /** @return array{ok: true, ticket_id: string}|array{ok: false, code: string, message: string} */
    private function place(string $userId, string $currencyId, float $entry, int $size, ?string $ipHash, ?string $clientId, ?string $challengeCode, ?\Illuminate\Support\Carbon $expiresAt) : array
    {
        if (! $this->options->enabled()) {
            return $this->error('disabled', 'Las partidas rápidas no están disponibles ahora.');
        }
        if (! $this->options->allows($currencyId, $entry, $size)) {
            return $this->error('invalid_option', 'Esa combinación de entrada y mesa no está disponible.');
        }

        // Un solo ticket abierto por jugador: un 'matching' en curso no se puede cambiar; uno 'searching' se reemplaza.
        $open = $this->db()->table('trivia_pvp_tickets')->where('user_id', $userId)->whereIn('status', ['searching', 'matching'])->value('status');
        if ($open === 'matching') {
            return $this->error('matching', 'Tu mesa se está armando; espera unos segundos.');
        }

        $violation = $this->spendingViolation($userId, $currencyId, $entry);
        if ($violation !== null) {
            return $this->error('limit_exceeded', $violation);
        }

        $id = BaseModel::generateSnowflakeId();

        try {
            $this->db()->transaction(function() use ($userId, $currencyId, $entry, $size, $ipHash, $clientId, $id, $challengeCode, $expiresAt) : void {
                $this->cancel($userId);
                $this->db()->table('trivia_pvp_tickets')->insert([
                    'id' => $id,
                    'user_id' => $userId,
                    'currency_id' => $currencyId,
                    'entry_fee' => $entry,
                    'size' => $size,
                    'rating' => $this->ratingOf($userId),
                    'ip_hash' => $ipHash,
                    'client_id' => $clientId !== null ? substr($clientId, 0, 64) : null,
                    'status' => 'searching',
                    'challenge_code' => $challengeCode,
                    'created_at' => now(),
                    'expires_at' => $expiresAt ?? now()->addSeconds(max(10, (int) config('trivia.pvp.search_timeout_seconds', 60))),
                ]);
            });
        } catch (Throwable $e) {
            // El índice único parcial rechaza una segunda búsqueda abierta que se coló en paralelo.
            Log::info('[TriviaPvpQueue] enqueue rechazado', ['user_id' => $userId, 'error' => $e->getMessage()]);

            return $this->error('already_searching', 'Ya estás buscando partida.');
        }

        return ['ok' => true, 'ticket_id' => $id];
    }

    private function ratingOf(string $userId) : int
    {
        return (int) (TriviaSkillRating::query()->where('user_id', $userId)->value('rating') ?? config('trivia.pvp.default_rating', 1000));
    }

    /** Juego responsable ANTES de ponerse a buscar (el cobro vuelve a validarlo al emparejar). */
    private function spendingViolation(string $userId, string $currencyId, float $entry) : ?string
    {
        try {
            $amountUsd = round($entry / max($this->exchangeRates->getActiveRate($currencyId), 0.0001), 4);
        } catch (Throwable) {
            return null; // sin tasa se valida al cobrar
        }

        $violation = app(ResponsibleGamingService::class)->violation($userId, $amountUsd);
        if ($violation === null) {
            return null;
        }

        return $violation['type'] === 'self_excluded'
            ? 'Tienes una autoexclusión activa: no puedes jugar con dinero ahora.'
            : 'Esta entrada superaría tu límite de gasto del periodo.';
    }
}
