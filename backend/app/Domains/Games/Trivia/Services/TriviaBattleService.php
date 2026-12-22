<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Enums\TriviaBattleAbility;
use App\Domains\Games\Trivia\Enums\TriviaBattleEffectType;
use App\Events\Games\Trivia\TriviaBattleAnnouncement;
use App\Events\Games\Trivia\TriviaBattleHint;
use App\Events\Games\Trivia\TriviaBattleStateUpdated;
use App\Models\BaseModel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ciclo de una partida Trivia Battle: resuelve las habilidades de cada ronda,
 * entrega la energía por responder y expone los efectos vigentes a quien
 * calcula tiempo y puntos.
 *
 * Todo está protegido por TRIVIA_BATTLE_ENABLED y por el ruleset de la sala:
 * en una sala clásica o con la función apagada ninguno de estos métodos hace
 * nada, así que Classic no paga costo ni cambia de comportamiento.
 */
final class TriviaBattleService
{
    /** Energía extra por responder estando en el tercio inferior (mínimo MIN_PLAYERS_FOR_COMEBACK jugadores). */
    public const ENERGY_COMEBACK = 3;
    public const ENERGY_CORRECT = 10;
    public const ENERGY_WRONG = 4;
    public const EVENT_RESOLUTION = 'battle_resolution';
    public const MIN_PLAYERS_FOR_COMEBACK = 4;

    public function __construct(
        private readonly TriviaBattleResourceService $resources,
    ) {
    }

    /**
     * Efectos del jugador que rigen en la pregunta `$questionIndex`.
     *
     * @return list<array{type: string, from: int, until: int, source: string, value: int}>
     */
    public function activeEffects(string $gameId, string $playerId, int $questionIndex) : array
    {
        $raw = DB::connection('pgsql_trivia')->table('trivia_battle_players')
            ->where('game_id', $gameId)
            ->where('player_id', $playerId)
            ->value('effects');

        return array_values(array_filter(
            json_decode((string) $raw, true) ?: [],
            fn (array $e) => $e['from'] <= $questionIndex && $questionIndex <= $e['until'],
        ));
    }

    /**
     * Tras abrir la pregunta, envía a cada jugador con Pista sus opciones
     * ocultas por su canal privado. La respuesta correcta nunca viaja.
     */
    public function deliverHints(string $gameId, string $questionId, int $questionIndex, int $correctIndex, int $optionCount) : void
    {
        $playerIds = DB::connection('pgsql_trivia')->table('trivia_battle_players')->where('game_id', $gameId)->pluck('player_id');

        foreach ($playerIds as $playerId) {
            $playerId = (string) $playerId;
            if (! $this->hasHint($gameId, $playerId, $questionIndex)) {
                continue;
            }

            try {
                broadcast(new TriviaBattleHint(
                    $playerId,
                    $gameId,
                    $questionId,
                    $this->hintHiddenIndexes($gameId, $questionId, $playerId, $correctIndex, $optionCount),
                ));
            } catch (Throwable $e) {
                Log::warning('[TriviaBattle] broadcast TriviaBattleHint falló: ' . $e->getMessage());
            }
        }
    }

    /**
     * Plazo efectivo de respuesta: Reloj lo recorta, pero nunca por debajo de
     * MIN_TIME_LIMIT_MS ni por encima del plazo base.
     */
    public function effectiveTimeLimitMs(int $baseMs, array $effects) : int
    {
        foreach ($effects as $effect) {
            if ($effect['type'] === TriviaBattleEffectType::TIME_DRAIN->value) {
                return min($baseMs, max(TriviaBattleAbility::MIN_TIME_LIMIT_MS, $baseMs - (int) $effect['value']));
            }
        }

        return $baseMs;
    }

    /**
     * Opciones incorrectas que la Pista oculta a un jugador: dos, elegidas de
     * forma determinista (misma pregunta y jugador → mismas opciones, así una
     * recarga no cambia la pista). Nunca incluye la correcta.
     *
     * @return list<int>
     */
    public function hintHiddenIndexes(string $gameId, string $questionId, string $playerId, int $correctIndex, int $optionCount) : array
    {
        $wrong = array_values(array_filter(range(0, $optionCount - 1), fn (int $i) => $i !== $correctIndex));
        usort($wrong, fn (int $a, int $b) => crc32("{$gameId}|{$questionId}|{$playerId}|{$a}") <=> crc32("{$gameId}|{$questionId}|{$playerId}|{$b}"));

        $hidden = array_slice($wrong, 0, min(2, max(0, count($wrong) - 1)));
        sort($hidden);

        return $hidden;
    }

    /** ¿La partida de esta sala se juega con reglas Battle? */
    public function isBattleRoom(string $roomId) : bool
    {
        if (! config('trivia.battle.enabled')) {
            return false;
        }

        return DB::connection('pgsql_trivia')->table('trivia_rooms')
            ->where('id', $roomId)
            ->value('ruleset') === 'battle';
    }

    /**
     * ¿Está el jugador en el tercio inferior del marcador? Con pocos jugadores
     * (duelo, 3 jugadores) no aplica: la ayuda es para partidas de varios.
     */
    public function isTrailing(string $gameId, string $playerId) : bool
    {
        $scores = DB::connection('pgsql_trivia')->table('trivia_scores')
            ->where('game_id', $gameId)
            ->pluck('final_score', 'player_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $total = count($scores);
        if ($total < self::MIN_PLAYERS_FOR_COMEBACK || ! isset($scores[$playerId])) {
            return false;
        }

        // Cuántos jugadores van estrictamente por delante (empates no penalizan).
        $ahead = count(array_filter($scores, fn (int $s) => $s > $scores[$playerId]));

        return $ahead >= (int) ceil($total * 2 / 3);
    }

    /**
     * Resuelve las habilidades lanzadas en la pregunta que acaba de terminar y
     * deja a cada jugador con los efectos de la siguiente. Idempotente: una
     * segunda llamada para la misma pregunta no hace nada. Se invoca justo
     * antes de abrir la pregunta siguiente.
     */
    public function resolveRound(string $gameId, string $questionId, int $questionIndex, int $baseTimeLimitMs, ?string $roomId = null) : void
    {
        $pgsql = DB::connection('pgsql_trivia');

        $states = $pgsql->transaction(function() use ($pgsql, $gameId, $questionId, $questionIndex) : ?array {
            // Mismo orden de bloqueo que el resto: partida y luego jugadores.
            $pgsql->table('trivia_games')->where('id', $gameId)->lockForUpdate()->first(['id']);

            $already = $pgsql->table('trivia_game_events')
                ->where('game_id', $gameId)
                ->where('type', self::EVENT_RESOLUTION)
                ->where('idempotency_key', 'resolve:' . $questionId)
                ->exists();
            if ($already) {
                return null;
            }

            $players = $pgsql->table('trivia_battle_players')->where('game_id', $gameId)->lockForUpdate()->get();
            $playerEffects = [];
            foreach ($players as $player) {
                $playerEffects[(string) $player->player_id] = json_decode((string) $player->effects, true) ?: [];
            }

            $actions = $pgsql->table('trivia_game_events')
                ->where('game_id', $gameId)
                ->where('type', TriviaBattleAbilityService::EVENT_ABILITY)
                ->whereRaw("payload->>'question_id' = ?", [$questionId])
                ->orderBy('sequence')
                ->get(['sequence', 'player_id', 'payload'])
                ->map(function($event) {
                    $payload = json_decode((string) $event->payload, true) ?: [];

                    return [
                        'sequence' => (int) $event->sequence,
                        'actor' => (string) $event->player_id,
                        'ability' => TriviaBattleAbility::from($payload['ability']),
                        'target' => $payload['target'] ?? null,
                    ];
                })
                ->all();

            $result = TriviaBattleEffectResolver::resolve($questionIndex, $playerEffects, $actions);

            foreach ($players as $player) {
                $pgsql->table('trivia_battle_players')
                    ->where('id', $player->id)
                    ->update([
                        'effects' => json_encode($result['effects'][(string) $player->player_id] ?? []),
                        'version' => $player->version + 1,
                        'updated_at' => now(),
                    ]);
            }

            $pgsql->table('trivia_game_events')->insert([
                'id' => BaseModel::generateSnowflakeId(),
                'game_id' => $gameId,
                'type' => self::EVENT_RESOLUTION,
                'player_id' => null,
                'source' => 'server',
                'idempotency_key' => 'resolve:' . $questionId,
                'payload' => json_encode(['question_id' => $questionId, 'question_index' => $questionIndex, 'outcomes' => $result['outcomes']]),
                'sequence' => (int) $pgsql->table('trivia_game_events')->where('game_id', $gameId)->max('sequence') + 1,
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // El índice único parcial no cubre filas sin player_id: la
            // idempotencia de la resolución la garantiza el bloqueo de la
            // partida más la comprobación `$already` de arriba.
            $announcements = [];
            foreach ($actions as $action) {
                if ($action['ability']->isAttack()) {
                    $announcements[] = [
                        'actor_id' => $action['actor'],
                        'target_id' => $action['target'],
                        'ability' => $action['ability']->value,
                        'label' => $action['ability']->label(),
                        'outcome' => $result['outcomes'][$action['sequence']] ?? null,
                    ];
                }
            }

            return ['effects' => $result['effects'], 'announcements' => $announcements];
        });

        if ($states === null) {
            return;
        }

        $this->broadcastState($gameId, $questionIndex + 1, $baseTimeLimitMs);

        if ($roomId !== null && $states['announcements'] !== []) {
            try {
                broadcast(new TriviaBattleAnnouncement($roomId, $gameId, $questionIndex, $states['announcements']));
            } catch (Throwable $e) {
                Log::warning('[TriviaBattle] broadcast TriviaBattleAnnouncement falló: ' . $e->getMessage());
            }
        }
    }

    /**
     * Energía por responder, una sola vez por pregunta (idempotente). Un fallo
     * aquí nunca debe afectar a la respuesta ya guardada.
     */
    public function rewardAnswer(string $gameId, string $playerId, string $questionId, bool $isCorrect) : void
    {
        try {
            $this->resources->ensurePlayer($gameId, $playerId);
            $this->resources->grantEnergy(
                $gameId,
                $playerId,
                $isCorrect ? self::ENERGY_CORRECT : self::ENERGY_WRONG,
                $isCorrect ? 'correct_answer' : 'wrong_answer',
                'answer:' . $questionId,
            );

            if ($this->isTrailing($gameId, $playerId)) {
                $this->resources->grantEnergy($gameId, $playerId, self::ENERGY_COMEBACK, 'comeback', 'comeback:' . $questionId);
            }
        } catch (Throwable $e) {
            Log::warning('[TriviaBattle] No se pudo acreditar energía por responder', [
                'game_id' => $gameId,
                'player_id' => $playerId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Modificadores de puntos de los efectos vigentes.
     *
     * @return array{double_points: bool, penalty_percent: int}
     */
    public function scoreModifiers(array $effects) : array
    {
        $double = false;
        $penalty = 0;
        foreach ($effects as $effect) {
            if ($effect['type'] === TriviaBattleEffectType::DOUBLE_POINTS->value) {
                $double = true;
            } elseif ($effect['type'] === TriviaBattleEffectType::SABOTAGE->value) {
                $penalty = max($penalty, (int) $effect['value']);
            }
        }

        return ['double_points' => $double, 'penalty_percent' => $penalty];
    }

    /**
     * Estado de batalla del jugador para hidratar la interfaz al cargar o
     * reconectar: energía, enfriamientos, efectos vigentes, catálogo y rivales.
     * Solo contiene datos propios del jugador (nunca la energía de los demás).
     *
     * @return array<string, mixed>
     */
    public function snapshotFor(string $gameId, string $roomId, string $playerId, int $questionIndex, ?array $currentQuestion = null) : array
    {
        $pgsql = DB::connection('pgsql_trivia');
        $row = $pgsql->table('trivia_battle_players')->where('game_id', $gameId)->where('player_id', $playerId)->first();

        $cooldowns = $row ? (json_decode((string) $row->cooldowns, true) ?: []) : [];
        $effects = $this->activeEffects($gameId, $playerId, $questionIndex);

        $myTeam = $pgsql->table('trivia_participants')
            ->where('room_id', $roomId)->where('user_id', $playerId)->whereNull('deleted_at')->value('team_id');

        $opponentIds = $pgsql->table('trivia_participants')
            ->where('room_id', $roomId)
            ->where('user_id', '!=', $playerId)
            // Los compañeros de equipo no son objetivos válidos.
            ->when($myTeam !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('team_id')->orWhere('team_id', '!=', $myTeam)))
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['eliminated', 'abandoned'])
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $opponents = User::query()->whereIn('id', $opponentIds)->get()->map(fn (User $u) => [
            'id' => (string) $u->id,
            'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? 'Jugador'),
        ])->values()->all();

        $hint = null;
        if ($currentQuestion !== null && $this->hasHint($gameId, $playerId, $questionIndex)) {
            $questionId = (string) ($currentQuestion['question_id'] ?? $currentQuestion['id'] ?? '');
            $hint = [
                'question_id' => $questionId,
                'hidden_indexes' => $this->hintHiddenIndexes(
                    $gameId,
                    $questionId,
                    $playerId,
                    (int) ($currentQuestion['correct_answer'] ?? $currentQuestion['correct_option_index'] ?? 0),
                    count($currentQuestion['options'] ?? []),
                ),
            ];
        }

        return [
            'hint' => $hint,
            'energy' => $row ? (int) $row->energy : 0,
            'max_energy' => TriviaBattleResourceService::MAX_ENERGY,
            'cooldowns' => (object) $cooldowns,
            'effects' => array_map(fn (array $e) => [
                'type' => $e['type'], 'from' => $e['from'], 'until' => $e['until'], 'value' => $e['value'],
            ], $effects),
            'abilities' => array_map(fn (TriviaBattleAbility $a) => [
                'key' => $a->value,
                'label' => $a->label(),
                'cost' => $a->cost(),
                'cooldown' => $a->cooldownQuestions(),
                'requires_target' => $a->requiresTarget(),
                'is_attack' => $a->isAttack(),
            ], TriviaBattleAbility::cases()),
            'opponents' => $opponents,
        ];
    }

    /**
     * Resumen de batalla de un jugador al terminar la partida (pantalla de
     * resultados). Se calcula con los eventos ya registrados; solo datos propios
     * y agregados: quién te atacó se cuenta, no se identifica.
     *
     * @return array{abilities: list<array{label: string, uses: int}>, energy_spent: int, final_energy: int, hits_landed: int, hits_blocked: int, hits_received: int, hits_shielded: int}
     */
    public function summaryFor(string $gameId, string $playerId) : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        $outcomes = [];
        foreach ($pgsql->table('trivia_game_events')->where('game_id', $gameId)->where('type', self::EVENT_RESOLUTION)->get(['payload']) as $event) {
            foreach ((json_decode((string) $event->payload, true)['outcomes'] ?? []) as $sequence => $outcome) {
                $outcomes[(int) $sequence] = (string) $outcome;
            }
        }

        $uses = [];
        $summary = ['hits_landed' => 0, 'hits_blocked' => 0, 'hits_received' => 0, 'hits_shielded' => 0, 'energy_spent' => 0];
        $blocked = [TriviaBattleEffectResolver::OUTCOME_BLOCKED_BY_SHIELD, TriviaBattleEffectResolver::OUTCOME_BLOCKED_BY_IMMUNITY];

        foreach ($pgsql->table('trivia_game_events')->where('game_id', $gameId)->where('type', TriviaBattleAbilityService::EVENT_ABILITY)->orderBy('sequence')->get(['player_id', 'payload', 'sequence']) as $event) {
            $payload = json_decode((string) $event->payload, true) ?: [];
            $ability = TriviaBattleAbility::tryFrom((string) ($payload['ability'] ?? ''));
            if (! $ability) {
                continue;
            }

            $outcome = $outcomes[(int) $event->sequence] ?? null;
            $mine = (string) $event->player_id === $playerId;
            $targetsMe = ($payload['target'] ?? null) === $playerId;

            if ($mine) {
                $uses[$ability->value] = ($uses[$ability->value] ?? 0) + 1;
                $summary['energy_spent'] += $ability->cost();
                if ($ability->isAttack()) {
                    $outcome === TriviaBattleEffectResolver::OUTCOME_APPLIED && $summary['hits_landed']++;
                    in_array($outcome, $blocked, true) && $summary['hits_blocked']++;
                }
            } elseif ($ability->isAttack() && $targetsMe) {
                $outcome === TriviaBattleEffectResolver::OUTCOME_APPLIED && $summary['hits_received']++;
                in_array($outcome, $blocked, true) && $summary['hits_shielded']++;
            }
        }

        return [
            'abilities' => array_values(array_map(
                fn (string $key, int $count) => ['label' => TriviaBattleAbility::from($key)->label(), 'uses' => $count],
                array_keys($uses),
                $uses,
            )),
            'final_energy' => $this->resources->energyOf($gameId, $playerId),
        ] + $summary;
    }

    /** Envía a cada jugador, por su canal privado, su energía y sus efectos. */
    private function broadcastState(string $gameId, int $questionIndex, int $baseTimeLimitMs) : void
    {
        $players = DB::connection('pgsql_trivia')->table('trivia_battle_players')->where('game_id', $gameId)->get();

        foreach ($players as $player) {
            $effects = array_values(array_filter(
                json_decode((string) $player->effects, true) ?: [],
                fn (array $e) => $e['from'] <= $questionIndex && $questionIndex <= $e['until'],
            ));

            try {
                broadcast(new TriviaBattleStateUpdated(
                    playerId: (string) $player->player_id,
                    gameId: $gameId,
                    energy: (int) $player->energy,
                    effects: array_map(fn (array $e) => [
                        'type' => $e['type'], 'from' => $e['from'], 'until' => $e['until'], 'value' => $e['value'],
                    ], $effects),
                    questionIndex: $questionIndex,
                    timeLimitMs: $this->effectiveTimeLimitMs($baseTimeLimitMs, $effects),
                ));
            } catch (Throwable $e) {
                Log::warning('[TriviaBattle] broadcast TriviaBattleStateUpdated falló: ' . $e->getMessage());
            }
        }
    }

    /** ¿Tiene el jugador una Pista vigente en esa pregunta? */
    private function hasHint(string $gameId, string $playerId, int $questionIndex) : bool
    {
        foreach ($this->activeEffects($gameId, $playerId, $questionIndex) as $effect) {
            if ($effect['type'] === TriviaBattleEffectType::HINT->value) {
                return true;
            }
        }

        return false;
    }
}
