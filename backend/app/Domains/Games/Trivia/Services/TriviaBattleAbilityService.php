<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Enums\TriviaBattleAbility;
use App\Domains\Games\Trivia\Exceptions\Battle\TriviaBattleException;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Models\BaseModel;
use Illuminate\Support\Facades\DB;

/**
 * Registra la activación de una habilidad de Trivia Battle.
 *
 * Valida contra el estado autoritativo del servidor (nunca contra lo que dice
 * el cliente): partida y sala Battle activas, pregunta abierta y vigente, no es
 * la última, jugador inscrito, objetivo válido, enfriamiento, una habilidad por
 * pregunta y energía suficiente. Todo el cobro y el registro ocurren en una
 * sola transacción: si cualquier comprobación falla, la energía no se descuenta.
 *
 * Esta clase solo registra la acción. Sus efectos los calcula
 * TriviaBattleEffectResolver al abrirse la pregunta siguiente.
 */
final class TriviaBattleAbilityService
{
    public const EVENT_ABILITY = 'battle_ability';

    public function __construct(
        private readonly GameStateRepositoryInterface $stateRepository,
        private readonly TriviaBattleResourceService $resources,
    ) {
    }

    /**
     * @return array{energy: int, replayed: bool, ability: string, applies_from_question: int}
     */
    public function activate(
        string $gameId,
        string $userId,
        TriviaBattleAbility $ability,
        ?string $targetId,
        string $questionId,
        string $idempotencyKey,
    ) : array {
        $state = $this->stateRepository->getState($gameId);
        if (! $state || ! $state->isActive() || ! config('trivia.battle.enabled')) {
            throw TriviaBattleException::notActive();
        }

        $room = TriviaRoom::find($state->roomId);
        if (! $room || ! $room->isBattle()) {
            throw TriviaBattleException::notActive();
        }

        $question = $this->stateRepository->getCurrentQuestion($gameId);
        $activeQuestionId = (string) ($question['question_id'] ?? $question['id'] ?? '');
        if (! $question || $activeQuestionId === '' || $activeQuestionId !== $questionId || ! empty($question['closed_at_ms'])) {
            throw TriviaBattleException::questionNotOpen();
        }

        // Los efectos rigen desde la pregunta siguiente: en la última no hay.
        if ($state->currentQuestionIndex >= $state->totalQuestions) {
            throw TriviaBattleException::finalQuestion();
        }

        if (! $this->isActiveParticipant($state->roomId, $userId)) {
            throw TriviaBattleException::playerNotInBattle();
        }

        if ($ability->requiresTarget()) {
            if ($targetId === null || $targetId === $userId || ! $this->isActiveParticipant($state->roomId, $targetId)) {
                throw TriviaBattleException::invalidTarget();
            }

            // Fuego amigo: en salas por equipos los ataques solo apuntan a rivales.
            if ($ability->isAttack() && $this->areTeammates($state->roomId, $userId, $targetId)) {
                throw TriviaBattleException::teammateTarget();
            }
        } else {
            $targetId = null;
        }

        $this->resources->ensurePlayer($gameId, $userId);
        if ($targetId !== null) {
            // El resolutor solo conoce a los jugadores con estado de batalla.
            $this->resources->ensurePlayer($gameId, $targetId);
        }
        $currentIndex = $state->currentQuestionIndex;
        $pgsql = DB::connection('pgsql_trivia');

        return $pgsql->transaction(function() use ($pgsql, $gameId, $userId, $ability, $targetId, $questionId, $idempotencyKey, $currentIndex) : array {
            // Cobra y deja bloqueadas la partida y la fila del jugador hasta el
            // final de esta transacción. Una repetición devuelve lo ya hecho.
            $spent = $this->resources->spendEnergy($gameId, $userId, $ability->cost(), $idempotencyKey, [
                'ability' => $ability->value,
                'target' => $targetId,
                'question_id' => $questionId,
            ]);

            $applies = $currentIndex + 1;
            if ($spent['replayed']) {
                return ['energy' => $spent['energy'], 'replayed' => true, 'ability' => $ability->value, 'applies_from_question' => $applies];
            }

            $player = $pgsql->table('trivia_battle_players')
                ->where('game_id', $gameId)
                ->where('player_id', $userId)
                ->first();

            $cooldowns = json_decode((string) $player->cooldowns, true) ?: [];
            $until = (int) ($cooldowns[$ability->value] ?? 0);
            if ($currentIndex < $until) {
                throw TriviaBattleException::abilityOnCooldown($ability->label(), $until - $currentIndex);
            }

            $alreadyUsed = $pgsql->table('trivia_game_events')
                ->where('game_id', $gameId)
                ->where('player_id', $userId)
                ->where('type', self::EVENT_ABILITY)
                ->whereRaw("payload->>'question_id' = ?", [$questionId])
                ->exists();
            if ($alreadyUsed) {
                throw TriviaBattleException::alreadyUsedAbility();
            }

            $pgsql->table('trivia_game_events')->insert([
                'id' => BaseModel::generateSnowflakeId(),
                'game_id' => $gameId,
                'type' => self::EVENT_ABILITY,
                'player_id' => $userId,
                'source' => 'server',
                'idempotency_key' => 'ability:' . $idempotencyKey,
                'payload' => json_encode([
                    'ability' => $ability->value,
                    'target' => $targetId,
                    'question_id' => $questionId,
                    'question_index' => $currentIndex,
                    'cost' => $ability->cost(),
                ]),
                'sequence' => (int) $pgsql->table('trivia_game_events')->where('game_id', $gameId)->max('sequence') + 1,
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $cooldowns[$ability->value] = $currentIndex + $ability->cooldownQuestions();
            $pgsql->table('trivia_battle_players')
                ->where('game_id', $gameId)
                ->where('player_id', $userId)
                ->update([
                    'cooldowns' => json_encode($cooldowns),
                    'version' => $player->version + 1,
                    'updated_at' => now(),
                ]);

            return ['energy' => $spent['energy'], 'replayed' => false, 'ability' => $ability->value, 'applies_from_question' => $applies];
        });
    }

    private function areTeammates(string $roomId, string $userId, string $targetId) : bool
    {
        $teams = DB::connection('pgsql_trivia')->table('trivia_participants')
            ->where('room_id', $roomId)
            ->whereIn('user_id', [$userId, $targetId])
            ->whereNull('deleted_at')
            ->pluck('team_id', 'user_id');

        $mine = $teams[$userId] ?? null;

        return $mine !== null && $mine === ($teams[$targetId] ?? null);
    }

    private function isActiveParticipant(string $roomId, string $userId) : bool
    {
        return DB::connection('pgsql_trivia')->table('trivia_participants')
            ->where('room_id', $roomId)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['registered', 'confirmed', 'playing'])
            ->exists();
    }
}
