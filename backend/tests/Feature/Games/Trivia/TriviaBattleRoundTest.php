<?php

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\GameEngineInterface;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaBattleBalanceReport;
use App\Domains\Games\Trivia\Services\TriviaBattleResourceService;
use App\Events\Games\Trivia\TriviaBattleAnnouncement;
use App\Events\Games\Trivia\TriviaBattleHint;
use App\Events\Games\Trivia\TriviaBattleStateUpdated;
use App\Http\Middleware\RoleMiddleware;
use App\Jobs\Games\Trivia\AdvanceTriviaQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Ronda completa de Trivia Battle con el motor real: habilidad en la pregunta
 * N → resolución al abrir la N+1 → efecto sobre tiempo y puntos → energía.
 */
class TriviaBattleRoundTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private string $gameId;
    private int $key = 0;
    /** @var array<int, User> */
    private array $players;
    private TriviaRoom $room;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Queue::fake();
        $this->withoutMiddleware(RoleMiddleware::class);
        config(['trivia.battle.enabled' => true]);
    }

    #[Test]
    public function a_duel_never_grants_comeback_energy() : void
    {
        $this->startGame('battle', 2);
        $pgsql = DB::connection('pgsql_trivia');
        foreach ($this->players as $i => $player) {
            $pgsql->table('trivia_scores')->insert([
                'id' => \App\Models\BaseModel::generateSnowflakeId(), 'game_id' => $this->gameId,
                'player_id' => (string) $player->id, 'final_score' => $i * 500,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertFalse(app(\App\Domains\Games\Trivia\Services\TriviaBattleService::class)->isTrailing($this->gameId, (string) $this->players[0]->id));
    }

    #[Test]
    public function attacks_against_a_teammate_are_rejected_and_teammates_are_not_listed_as_targets() : void
    {
        $this->startGame('battle', 3);
        [$me, $mate, $rival] = $this->players;
        $pgsql = DB::connection('pgsql_trivia');
        $teamId = \App\Models\BaseModel::generateSnowflakeId();
        $pgsql->table('trivia_teams')->insert([
            'id' => $teamId, 'room_id' => (string) $this->room->id, 'name' => 'Rojo', 'team_number' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $pgsql->table('trivia_participants')->where('room_id', (string) $this->room->id)
            ->whereIn('user_id', [(string) $me->id, (string) $mate->id])->update(['team_id' => $teamId]);

        $this->fund($me, 90);
        $q1 = (string) $this->currentQuestion()['question_id'];

        $this->activate($me, 'sabotage', (string) $mate->id, $q1)->assertStatus(422)
            ->assertJsonFragment(['message' => 'No puedes atacar a un compañero de equipo.']);
        $this->activate($me, 'sabotage', (string) $rival->id, $q1)->assertOk();

        $this->actingAs($me)->get(route('trivia.play', $this->gameId))->assertInertia(fn ($page) => $page
            ->has('battle.opponents', 1)
            ->where('battle.opponents.0.id', (string) $rival->id));
    }

    #[Test]
    public function attacks_are_announced_publicly_without_energy_data() : void
    {
        $this->startGame('battle');
        [$attacker, $victim] = $this->players;
        $this->fund($attacker, 50);
        $q1 = (string) $this->currentQuestion()['question_id'];
        $this->activate($attacker, 'sabotage', (string) $victim->id, $q1)->assertOk();

        Event::fake([TriviaBattleAnnouncement::class, TriviaBattleStateUpdated::class]);
        $this->advance($q1);

        Event::assertDispatched(TriviaBattleAnnouncement::class, function(TriviaBattleAnnouncement $e) use ($attacker, $victim) {
            return $e->roomId === (string) $this->room->id
                && count($e->attacks) === 1
                && $e->attacks[0]['actor_id'] === (string) $attacker->id
                && $e->attacks[0]['target_id'] === (string) $victim->id
                && $e->attacks[0]['outcome'] === 'applied'
                && ! array_key_exists('energy', $e->broadcastWith());
        });
    }

    #[Test]
    public function classic_rooms_get_no_battle_state_energy_or_modifiers() : void
    {
        $this->startGame('classic');
        [$a] = $this->players;
        $q1 = (string) $this->currentQuestion()['question_id'];

        usleep(350_000);
        $this->answer($a, $q1, 2)->assertOk();
        $this->advance($q1);

        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_battle_players')->where('game_id', $this->gameId)->count());
        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_game_events')->where('game_id', $this->gameId)->count());
        $points = (int) DB::connection('pgsql_trivia')->table('trivia_answers')->where('game_id', $this->gameId)->value('points_earned');
        $this->assertGreaterThan(1450, $points);
    }

    #[Test]
    public function hint_hides_two_wrong_options_privately_and_survives_a_reload() : void
    {
        $this->startGame('battle');
        [$me] = $this->players;
        $this->fund($me, 50);

        $q1 = (string) $this->currentQuestion()['question_id'];
        $this->activate($me, 'hint', null, $q1)->assertOk();

        Event::fake([TriviaBattleHint::class, TriviaBattleStateUpdated::class]);
        $this->advance($q1);

        $q2 = $this->currentQuestion();
        Event::assertDispatched(TriviaBattleHint::class, function(TriviaBattleHint $e) use ($me, $q2) {
            return $e->playerId === (string) $me->id
                && $e->questionId === (string) $q2['question_id']
                && count($e->hiddenIndexes) === 2
                && ! in_array(2, $e->hiddenIndexes, true); // 2 es la correcta
        });
        // El rival no recibe pista.
        Event::assertDispatchedTimes(TriviaBattleHint::class, 1);

        $this->actingAs($me)->get(route('trivia.play', $this->gameId))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('battle.hint.question_id', (string) $q2['question_id'])
                ->has('battle.hint.hidden_indexes', 2));
    }

    #[Test]
    public function sabotage_cuts_the_victims_points_on_the_next_question_and_answers_feed_energy() : void
    {
        $this->startGame('battle');
        [$attacker, $victim] = $this->players;
        $this->fund($attacker, 50);

        $q1 = (string) $this->currentQuestion()['question_id'];
        $this->activate($attacker, 'sabotage', (string) $victim->id, $q1)->assertOk();
        $this->advance($q1);

        $q2 = (string) $this->currentQuestion()['question_id'];
        $this->assertNotSame($q1, $q2);
        usleep(350_000);
        $this->answer($victim, $q2, 2)->assertOk();

        $points = (int) DB::connection('pgsql_trivia')->table('trivia_answers')
            ->where('game_id', $this->gameId)->where('player_id', (string) $victim->id)->value('points_earned');
        $this->assertGreaterThan(1000, $points);
        $this->assertLessThanOrEqual(1050, $points); // 1500 * 70 %

        // Una respuesta correcta da energía, una sola vez por pregunta.
        $this->assertSame(10, $this->energy()->energyOf($this->gameId, (string) $victim->id));
    }

    #[Test]
    public function the_admin_room_forms_know_whether_battle_is_available() : void
    {
        \Illuminate\Support\Facades\Gate::before(fn () => true);
        $admin = User::factory()->create();

        config(['trivia.battle.enabled' => false]);
        $this->actingAs($admin)->get(route('trivia-rooms-admin.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('battleEnabled', false));

        config(['trivia.battle.enabled' => true]);
        $this->actingAs($admin)->get(route('trivia-rooms-admin.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('battleEnabled', true));

        $room = TriviaRoom::create([
            'code' => 'ED' . strtoupper(Str::random(4)), 'title' => 'Editable', 'host_id' => (string) $admin->id,
            'status' => 'waiting', 'ruleset' => 'battle', 'max_players' => 10, 'question_count' => 3, 'time_per_question' => 30,
        ]);
        $this->actingAs($admin)->get(route('trivia-rooms-admin.edit', $room->id))->assertOk()
            ->assertInertia(fn ($page) => $page->where('battleEnabled', true)->where('room.ruleset', 'battle'));
    }

    #[Test]
    public function the_balance_alerts_flag_dominant_weak_and_overpowered_abilities() : void
    {
        $abilities = [];
        foreach (\App\Domains\Games\Trivia\Enums\TriviaBattleAbility::cases() as $a) {
            $abilities[$a->value] = ['uses' => 0, 'usage_share' => 0.1, 'energy_spent' => 0, 'win_rate_when_used' => 0.5];
        }
        $abilities['sabotage'] = ['uses' => 60, 'usage_share' => 0.5, 'energy_spent' => 2100, 'win_rate_when_used' => 0.7];
        $abilities['purge'] = ['uses' => 2, 'usage_share' => 0.02, 'energy_spent' => 40, 'win_rate_when_used' => null];

        $alerts = app(TriviaBattleBalanceReport::class)->alerts([
            'games' => 30, 'players' => 60, 'abilities' => $abilities,
            'energy' => ['avg_unused_at_end' => 62.0, 'avg_abilities_per_player' => 1.2], 'alerts' => [],
        ]);

        $text = implode("\n", $alerts);
        $this->assertStringContainsString('Sabotaje concentra', $text);
        $this->assertStringContainsString('exceso de poder', $text);
        $this->assertStringContainsString('Purga casi no se usa', $text);
        $this->assertStringContainsString('sin gastar', $text);
    }

    #[Test]
    public function the_balance_report_summarizes_finished_battle_games() : void
    {
        $this->startGame('battle');
        [$attacker, $victim] = $this->players;
        $this->fund($attacker, 50);
        $q1 = (string) $this->currentQuestion()['question_id'];
        $this->activate($attacker, 'sabotage', (string) $victim->id, $q1)->assertOk();
        $this->advance($q1);

        $pgsql = DB::connection('pgsql_trivia');
        $pgsql->table('trivia_games')->where('id', $this->gameId)->update(['status' => 'finished']);
        foreach ([[$attacker, 900], [$victim, 400]] as [$user, $score]) {
            $pgsql->table('trivia_scores')->updateOrInsert(
                ['game_id' => $this->gameId, 'player_id' => (string) $user->id],
                ['id' => \App\Models\BaseModel::generateSnowflakeId(), 'final_score' => $score, 'created_at' => now(), 'updated_at' => now()],
            );
        }

        $report = app(TriviaBattleBalanceReport::class)->generate();

        $this->assertSame(1, $report['games']);
        $this->assertSame(1, $report['abilities']['sabotage']['uses']);
        $this->assertSame(35, $report['abilities']['sabotage']['energy_spent']);
        $this->assertSame(1, $report['abilities']['sabotage']['applied']);
        $this->assertSame(1.0, $report['abilities']['sabotage']['win_rate_when_used']);
        $this->assertSame(0, $report['abilities']['shield']['uses']);
        $this->assertStringContainsString('al menos', $report['alerts'][0]); // pocas partidas

        $this->artisan('trivia:battle-report', ['--json' => true])->assertExitCode(0);
    }

    #[Test]
    public function the_play_page_has_no_battle_state_in_classic_rooms() : void
    {
        $this->startGame('classic');

        $this->actingAs($this->players[0])->get(route('trivia.play', $this->gameId))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('battle', null));
    }

    #[Test]
    public function the_play_page_hydrates_only_the_players_own_battle_state() : void
    {
        $this->startGame('battle');
        [$me, $rival] = $this->players;
        $this->fund($me, 40);
        $this->fund($rival, 90);

        $this->actingAs($me)->get(route('trivia.play', $this->gameId))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('battle.energy', 40)
                ->where('battle.max_energy', 100)
                ->has('battle.abilities', 6)
                ->has('battle.opponents', 1)
                ->where('battle.opponents.0.id', (string) $rival->id));
    }

    #[Test]
    public function the_resolution_is_idempotent_and_each_player_gets_a_private_state_event() : void
    {
        $this->startGame('battle');
        [$attacker, $victim] = $this->players;
        $this->fund($attacker, 50);
        $q1 = (string) $this->currentQuestion()['question_id'];
        $this->activate($attacker, 'time_drain', (string) $victim->id, $q1)->assertOk();

        Event::fake([TriviaBattleStateUpdated::class]);
        $service = app(\App\Domains\Games\Trivia\Services\TriviaBattleService::class);
        $service->resolveRound($this->gameId, $q1, 1, 30_000);
        $service->resolveRound($this->gameId, $q1, 1, 30_000);

        $this->assertSame(1, DB::connection('pgsql_trivia')->table('trivia_game_events')->where('game_id', $this->gameId)->where('type', 'battle_resolution')->count());
        Event::assertDispatchedTimes(TriviaBattleStateUpdated::class, 2);
        Event::assertDispatched(TriviaBattleStateUpdated::class, fn ($e) => $e->playerId === (string) $victim->id
            && $e->timeLimitMs === 26_000
            && $e->questionIndex === 2);
        // La energía del atacante no se filtra al rival: va solo por su canal.
        Event::assertDispatched(TriviaBattleStateUpdated::class, fn ($e) => $e->playerId === (string) $attacker->id && $e->energy === 20);
    }

    #[Test]
    public function the_results_page_shows_each_players_own_battle_summary() : void
    {
        $this->startGame('battle');
        [$attacker, $victim] = $this->players;
        $this->fund($attacker, 50);
        $q1 = (string) $this->currentQuestion()['question_id'];
        $this->activate($attacker, 'sabotage', (string) $victim->id, $q1)->assertOk();
        $this->advance($q1);

        $pgsql = DB::connection('pgsql_trivia');
        $pgsql->table('trivia_games')->where('id', $this->gameId)->update(['status' => 'finished']);
        foreach ([[$attacker, 900], [$victim, 400]] as [$user, $score]) {
            $pgsql->table('trivia_scores')->updateOrInsert(
                ['game_id' => $this->gameId, 'player_id' => (string) $user->id],
                ['id' => \App\Models\BaseModel::generateSnowflakeId(), 'final_score' => $score, 'created_at' => now(), 'updated_at' => now()],
            );
        }

        $this->actingAs($attacker)->get(route('trivia.play.results', $this->gameId))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('battle.hits_landed', 1)
                ->where('battle.hits_received', 0)
                ->where('battle.energy_spent', 35)
                ->where('battle.final_energy', 15)
                ->where('battle.abilities.0.label', 'Sabotaje'));

        $this->actingAs($victim)->get(route('trivia.play.results', $this->gameId))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('battle.hits_received', 1)
                ->where('battle.hits_landed', 0)
                ->has('battle.abilities', 0));
    }

    #[Test]
    public function time_drain_shortens_the_victims_deadline() : void
    {
        $this->startGame('battle');
        [$attacker, $victim] = $this->players;
        $this->fund($attacker, 50);

        $q1 = (string) $this->currentQuestion()['question_id'];
        $this->activate($attacker, 'time_drain', (string) $victim->id, $q1)->assertOk();
        $this->advance($q1);

        // Plazo base 30 s; con Reloj queda en 26 s. A los 28 s el rival aún
        // llegaría a tiempo, la víctima ya no.
        $q2 = $this->currentQuestion();
        $q2['server_timestamp_ms'] = microtime(true) * 1000 - 28_000;
        app(GameStateRepositoryInterface::class)->saveCurrentQuestion($this->gameId, $q2);

        $this->answer($victim, (string) $q2['question_id'], 2)->assertOk()->assertJson(['is_late' => true]);
        $this->answer($attacker, (string) $q2['question_id'], 2)->assertOk()->assertJson(['is_late' => false]);
    }

    #[Test]
    public function trailing_players_in_a_free_for_all_get_comeback_energy() : void
    {
        $this->startGame('battle', 4);
        $pgsql = DB::connection('pgsql_trivia');
        foreach ($this->players as $i => $player) {
            $pgsql->table('trivia_scores')->insert([
                'id' => \App\Models\BaseModel::generateSnowflakeId(), 'game_id' => $this->gameId,
                'player_id' => (string) $player->id, 'final_score' => 1000 - $i * 200,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $service = app(\App\Domains\Games\Trivia\Services\TriviaBattleService::class);

        $this->assertFalse($service->isTrailing($this->gameId, (string) $this->players[0]->id));
        $this->assertTrue($service->isTrailing($this->gameId, (string) $this->players[3]->id));

        $q = (string) $this->currentQuestion()['question_id'];
        $service->rewardAnswer($this->gameId, (string) $this->players[3]->id, $q, false);
        $service->rewardAnswer($this->gameId, (string) $this->players[3]->id, $q, false); // idempotente
        $service->rewardAnswer($this->gameId, (string) $this->players[0]->id, $q, false);

        $this->assertSame(4 + 3, $this->energy()->energyOf($this->gameId, (string) $this->players[3]->id));
        $this->assertSame(4, $this->energy()->energyOf($this->gameId, (string) $this->players[0]->id));
    }

    private function activate(User $user, string $ability, ?string $target, string $questionId)
    {
        return $this->actingAs($user)->postJson("/trivia-game/game/{$this->gameId}/battle/ability", array_filter([
            'ability' => $ability,
            'target_player_id' => $target,
            'question_id' => $questionId,
            'idempotency_key' => 'round-key-' . str_pad((string) ++$this->key, 6, '0', STR_PAD_LEFT),
        ], fn ($v) => $v !== null));
    }

    private function advance(string $questionId) : void
    {
        app(GameEngineInterface::class)->closeQuestion($this->gameId, $questionId, 'timeout');
        app()->call([new AdvanceTriviaQuestion($this->gameId, $questionId, AdvanceTriviaQuestion::PHASE_ADVANCE), 'handle']);
    }

    private function answer(User $player, string $questionId, int $option)
    {
        return $this->actingAs($player)->postJson(route('trivia-games.game.answer', $this->gameId), [
            'question_id' => $questionId,
            'selected_option_index' => $option,
            'response_time_ms' => 400,
        ]);
    }

    private function currentQuestion() : array
    {
        $current = app(GameStateRepositoryInterface::class)->getCurrentQuestion($this->gameId);
        $this->assertNotNull($current);

        return $current;
    }

    private function energy() : TriviaBattleResourceService
    {
        return app(TriviaBattleResourceService::class);
    }

    private function fund(User $player, int $amount) : void
    {
        $this->energy()->ensurePlayer($this->gameId, (string) $player->id);
        $this->energy()->grantEnergy($this->gameId, (string) $player->id, $amount, 'test');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function startGame(string $ruleset, int $playerCount = 2) : void
    {
        $this->room = TriviaRoom::create([
            'code' => 'BR' . strtoupper(Str::random(4)),
            'title' => 'Ronda Battle',
            'host_id' => '1',
            'status' => 'waiting',
            'ruleset' => $ruleset,
            'max_players' => 10,
            'question_count' => 3,
            'time_per_question' => 30,
        ]);

        foreach ([1, 2, 3] as $n) {
            TriviaQuestion::create([
                'question_text' => "Pregunta {$n}",
                'options' => ['A', 'B', 'C', 'D'],
                'correct_option_index' => 2,
                'time_limit_seconds' => 15,
                'is_active' => true,
            ]);
        }

        $this->players = [];
        for ($i = 0; $i < $playerCount; $i++) {
            $this->players[] = User::factory()->create();
        }
        $join = app(JoinRoomAction::class);
        foreach ($this->players as $i => $player) {
            $join->execute((string) $this->room->id, (string) $player->id, "Jugador {$i}");
        }

        $this->gameId = app(StartGameAction::class)->execute((string) $this->room->id, null, [])->gameId;
    }
}
