<?php

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\DTOs\GameStateDTO;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaBattleResourceService;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Activación de habilidades de Trivia Battle: todo se valida contra el estado
 * del servidor y un rechazo nunca deja la energía descontada.
 */
class TriviaBattleAbilityTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];
    private User $a;
    private User $b;
    private string $gameId;
    private int $key = 0;

    private TriviaRoom $room;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        $this->withoutMiddleware(RoleMiddleware::class);
        config(['trivia.battle.enabled' => true]);

        $this->room = TriviaRoom::create([
            'code' => 'BT' . strtoupper(Str::random(4)),
            'title' => 'Duelo Battle',
            'host_id' => '900000000000000001',
            'status' => 'playing',
            'ruleset' => 'battle',
            'max_players' => 2,
            'question_count' => 5,
            'time_per_question' => 15,
        ]);
        $this->gameId = (string) TriviaGame::create([
            'room_id' => (string) $this->room->id,
            'game_code' => strtoupper(Str::random(6)),
            'status' => 'playing',
            'time_per_question' => 15,
        ])->id;

        $this->a = User::factory()->create();
        $this->b = User::factory()->create();
        foreach ([$this->a, $this->b] as $user) {
            $this->enroll($user);
            app(TriviaBattleResourceService::class)->ensurePlayer($this->gameId, (string) $user->id);
        }

        $this->openQuestion(index: 2, id: 'q-2');
    }

    #[Test]
    public function a_closed_or_stale_question_is_rejected() : void
    {
        $this->giveEnergy($this->a, 100);

        $this->activate($this->a, 'shield', null, null, 'q-otra')->assertStatus(409);

        $this->openQuestion(index: 2, id: 'q-2', closed: true);
        $this->activate($this->a, 'shield')->assertStatus(409);
        $this->assertSame(100, app(TriviaBattleResourceService::class)->energyOf($this->gameId, (string) $this->a->id));
    }

    #[Test]
    public function a_player_who_is_not_enrolled_cannot_use_abilities() : void
    {
        $outsider = User::factory()->create();

        $this->activate($outsider, 'shield')->assertStatus(403);
    }

    #[Test]
    public function a_repeated_idempotency_key_does_not_charge_twice() : void
    {
        $this->giveEnergy($this->a, 100);
        $key = 'same-key-0001';

        $this->activate($this->a, 'shield', null, $key)->assertOk()->assertJson(['replayed' => false]);
        $this->activate($this->a, 'shield', null, $key)->assertOk()->assertJson(['replayed' => true, 'energy' => 75]);

        $this->assertSame(75, app(TriviaBattleResourceService::class)->energyOf($this->gameId, (string) $this->a->id));
        $this->assertSame(1, $this->events('battle_ability')->count());
    }

    #[Test]
    public function abilities_are_rejected_on_the_final_question() : void
    {
        $this->giveEnergy($this->a, 100);
        $this->openQuestion(index: 5, id: 'q-5');

        $this->activate($this->a, 'shield', null, null, 'q-5')->assertStatus(409);
    }

    #[Test]
    public function an_ability_on_cooldown_is_rejected_and_not_charged() : void
    {
        $this->giveEnergy($this->a, 100);
        $this->activate($this->a, 'shield')->assertOk(); // enfriamiento 3 desde la pregunta 2

        $this->openQuestion(index: 3, id: 'q-3');
        $this->activate($this->a, 'shield', null, null, 'q-3')->assertStatus(422);
        $this->assertSame(75, app(TriviaBattleResourceService::class)->energyOf($this->gameId, (string) $this->a->id));

        $this->openQuestion(index: 4, id: 'q-4');
        $this->activate($this->a, 'purge', null, null, 'q-4')->assertOk(); // otra habilidad sí puede
    }

    #[Test]
    public function an_attack_is_registered_charges_energy_and_sets_the_cooldown() : void
    {
        $this->giveEnergy($this->a, 50);

        $response = $this->activate($this->a, 'time_drain', (string) $this->b->id)->assertOk();

        $response->assertJson(['success' => true, 'energy' => 20, 'replayed' => false, 'applies_from_question' => 3]);
        $this->assertSame(1, $this->events('battle_ability')->count());
        $cooldowns = json_decode(DB::connection('pgsql_trivia')->table('trivia_battle_players')
            ->where('game_id', $this->gameId)->where('player_id', (string) $this->a->id)->value('cooldowns'), true);
        $this->assertSame(4, $cooldowns['time_drain']);
    }

    #[Test]
    public function attacks_need_a_valid_rival() : void
    {
        $this->giveEnergy($this->a, 100);
        $outsider = User::factory()->create();

        $this->activate($this->a, 'time_drain', null)->assertStatus(422);
        $this->activate($this->a, 'time_drain', (string) $this->a->id)->assertStatus(422);
        $this->activate($this->a, 'time_drain', (string) $outsider->id)->assertStatus(422);

        $this->assertSame(100, app(TriviaBattleResourceService::class)->energyOf($this->gameId, (string) $this->a->id));
    }

    #[Test]
    public function classic_rooms_and_a_disabled_feature_reject_abilities() : void
    {
        $this->giveEnergy($this->a, 100);

        config(['trivia.battle.enabled' => false]);
        $this->activate($this->a, 'shield')->assertStatus(422);

        config(['trivia.battle.enabled' => true]);
        $this->room->update(['ruleset' => 'classic']);
        $this->activate($this->a, 'shield')->assertStatus(422);
    }

    #[Test]
    public function insufficient_energy_is_rejected_without_changes() : void
    {
        $this->giveEnergy($this->a, 10);

        $this->activate($this->a, 'time_drain', (string) $this->b->id)->assertStatus(422);

        $this->assertSame(10, app(TriviaBattleResourceService::class)->energyOf($this->gameId, (string) $this->a->id));
        $this->assertSame(0, $this->events('battle_ability')->count());
    }

    #[Test]
    public function only_one_ability_per_question_and_the_rejected_one_is_not_charged() : void
    {
        $this->giveEnergy($this->a, 100);

        $this->activate($this->a, 'shield')->assertOk();
        $this->activate($this->a, 'purge')->assertStatus(409);

        $this->assertSame(75, app(TriviaBattleResourceService::class)->energyOf($this->gameId, (string) $this->a->id));
    }

    #[Test]
    public function the_request_format_is_validated() : void
    {
        $this->actingAs($this->a)->postJson("/trivia-game/game/{$this->gameId}/battle/ability", [])->assertStatus(422);
        $this->actingAs($this->a)->postJson("/trivia-game/game/{$this->gameId}/battle/ability", [
            'ability' => 'nuke', 'question_id' => 'q-2', 'idempotency_key' => 'abcdefgh1',
        ])->assertStatus(422);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function activate(User $user, string $ability, ?string $target = null, ?string $key = null, string $questionId = 'q-2')
    {
        return $this->actingAs($user)->postJson("/trivia-game/game/{$this->gameId}/battle/ability", array_filter([
            'ability' => $ability,
            'target_player_id' => $target,
            'question_id' => $questionId,
            'idempotency_key' => $key ?? 'key-' . str_pad((string) ++$this->key, 8, '0', STR_PAD_LEFT),
        ], fn ($v) => $v !== null));
    }

    private function enroll(User $user) : void
    {
        DB::connection('pgsql_trivia')->table('trivia_participants')->insert([
            'id' => Str::random(20),
            'room_id' => (string) $this->room->id,
            'user_id' => (string) $user->id,
            'status' => 'confirmed',
            'registered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function events(string $type)
    {
        return DB::connection('pgsql_trivia')->table('trivia_game_events')->where('game_id', $this->gameId)->where('type', $type);
    }

    private function giveEnergy(User $user, int $amount) : void
    {
        app(TriviaBattleResourceService::class)->grantEnergy($this->gameId, (string) $user->id, $amount, 'test');
    }

    private function openQuestion(int $index, string $id, bool $closed = false) : void
    {
        $repo = app(GameStateRepositoryInterface::class);
        $repo->saveState($this->gameId, GameStateDTO::fromArray([
            'game_id' => $this->gameId,
            'room_id' => (string) $this->room->id,
            'status' => 'active',
            'current_question_index' => $index,
            'total_questions' => 5,
            'player_ids' => [(string) $this->a->id, (string) $this->b->id],
        ]));
        $repo->saveCurrentQuestion($this->gameId, array_filter([
            'question_id' => $id,
            'server_timestamp_ms' => microtime(true) * 1000,
            'closed_at_ms' => $closed ? microtime(true) * 1000 : null,
        ]));
    }
}
