<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Models\TriviaIntegritySignal;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaIntegrityService;
use App\Models\BaseModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Señales de posible trampa al terminar la partida: indicios para revisar, nunca sanciones. */
class TriviaIntegrityServiceTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private string $gameId;

    /** @var list<string> */
    private array $p = [];

    /** @var list<string> */
    private array $questions = [];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Cache::flush();
        Queue::fake();
        config(['trivia.integrity.min_answers' => 4, 'trivia.integrity.shared_wrong_min' => 3]);

        $room = TriviaRoom::create(['code' => 'IN' . strtoupper(Str::random(4)), 'title' => 'Integridad', 'host_id' => '1', 'status' => 'waiting', 'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15]);
        foreach (range(1, 5) as $n) {
            $this->questions[] = (string) TriviaQuestion::create(['question_text' => "P{$n}", 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => true])->id;
        }
        foreach ([1, 2, 3] as $n) {
            $user = User::factory()->create();
            $this->p[] = (string) $user->id;
            app(JoinRoomAction::class)->execute((string) $room->id, (string) $user->id, "Jugador {$n}");
        }
        $this->gameId = app(StartGameAction::class)->execute((string) $room->id, null, [])->gameId;
    }

    public function test_a_robotic_perfect_player_is_flagged_and_a_human_one_is_not() : void
    {
        foreach ($this->questions as $i => $q) {
            $this->answer($this->p[0], $q, 0, 700 + ($i % 2) * 10, true, 'net-a');            // casi idéntico, todo correcto y veloz
            $this->answer($this->p[1], $q, $i % 2 ? 1 : 0, [2100, 5200, 3300, 8400, 4100][$i], $i % 2 === 0, 'net-b'); // humano
        }

        $types = collect(app(TriviaIntegrityService::class)->detect($this->gameId));

        $this->assertEqualsCanonicalizing([TriviaIntegrityService::UNIFORM_TIMING, TriviaIntegrityService::FAST_PERFECT], $types->where('user_id', $this->p[0])->pluck('type')->all());
        $this->assertCount(0, $types->where('user_id', $this->p[1]));
    }

    public function test_analyze_replaces_previous_signals_and_can_be_switched_off() : void
    {
        foreach ($this->questions as $i => $q) {
            $this->answer($this->p[0], $q, 0, 700, true, 'x');
        }
        $service = app(TriviaIntegrityService::class);

        $service->analyze($this->gameId);
        $service->analyze($this->gameId);
        $this->assertSame(2, TriviaIntegritySignal::query()->where('game_id', $this->gameId)->count(), 'reanalizar no duplica');

        config(['trivia.integrity.enabled' => false]);
        TriviaIntegritySignal::query()->delete();
        $service->analyze($this->gameId);
        $this->assertSame(0, TriviaIntegritySignal::query()->count());
    }

    public function test_leaving_the_tab_is_only_flagged_when_combined_with_near_perfect_answers() : void
    {
        config(['trivia.integrity.tab_away_min_share' => 0.6, 'trivia.integrity.tab_away_min_accuracy' => 0.85]);
        foreach ($this->questions as $i => $q) {
            $this->answer($this->p[0], $q, 0, 4000 + $i * 900, true, 'a', blur: 1, hiddenMs: 3000);        // sale casi siempre y acierta todo
            $this->answer($this->p[1], $q, $i < 2 ? 0 : 1, 3000 + $i * 700, $i < 2, 'b', blur: 2, hiddenMs: 5000); // sale siempre pero falla: no es indicio
            $this->answer($this->p[2], $q, 0, 2500 + $i * 1100, true, 'c');                              // el cliente no informó (null): no cuenta
        }

        app(TriviaIntegrityService::class)->analyze($this->gameId);

        $signals = TriviaIntegritySignal::query()->where('game_id', $this->gameId)->where('type', TriviaIntegrityService::TAB_AWAY)->get();
        $this->assertCount(1, $signals);
        $this->assertSame($this->p[0], (string) $signals->first()->user_id);
        $this->assertSame(5, $signals->first()->count);
        $this->assertSame(15000, $signals->first()->detail['hidden_ms']);
    }

    public function test_players_answering_from_the_same_network_are_flagged_once_per_pair() : void
    {
        $net = TriviaIntegrityService::networkHash('203.0.113.9');
        foreach ($this->questions as $i => $q) {
            $this->answer($this->p[0], $q, 0, 3000 + $i * 900, true, $net);
            $this->answer($this->p[1], $q, 1, 4100 + $i * 600, false, $net);
            $this->answer($this->p[2], $q, 0, 2400 + $i * 1300, true, TriviaIntegrityService::networkHash('198.51.100.7'));
        }

        $signals = collect(app(TriviaIntegrityService::class)->detect($this->gameId))->where('type', TriviaIntegrityService::SHARED_NETWORK);

        $this->assertCount(1, $signals);
        $this->assertEqualsCanonicalizing([$this->p[0], $this->p[1]], [$signals->first()['user_id'], $signals->first()['other_user_id']]);
        $this->assertNotSame('203.0.113.9', $net, 'se guarda una huella, no la IP');
        $this->assertSame(16, strlen((string) $net));
    }

    public function test_two_players_repeating_the_same_unpopular_wrong_option_are_flagged() : void
    {
        foreach ($this->questions as $i => $q) {
            // p0 y p1 coinciden en la misma incorrecta (opción 2) en 4 preguntas; p2 elige otra o acierta.
            $shared = $i < 4;
            $this->answer($this->p[0], $q, $shared ? 2 : 0, 3000 + $i * 900, ! $shared, 'n0');
            $this->answer($this->p[1], $q, $shared ? 2 : 0, 4000 + $i * 700, ! $shared, 'n1');
            $this->answer($this->p[2], $q, $i % 2 ? 0 : 3, 2500 + $i * 1100, (bool) ($i % 2), 'n2');
        }

        $signals = collect(app(TriviaIntegrityService::class)->detect($this->gameId))->where('type', TriviaIntegrityService::SHARED_WRONG);

        $this->assertCount(1, $signals);
        $pair = [$signals->first()['user_id'], $signals->first()['other_user_id']];
        sort($pair);
        $this->assertEqualsCanonicalizing([$this->p[0], $this->p[1]], $pair);
        $this->assertSame(4, $signals->first()['count']);
    }

    private function answer(string $player, string $question, int $option, int $ms, bool $correct, ?string $net, ?int $blur = null, ?int $hiddenMs = null) : void
    {
        DB::connection('pgsql_trivia')->table('trivia_answers')->insert([
            'id' => BaseModel::generateSnowflakeId(), 'game_id' => $this->gameId, 'player_id' => $player, 'question_id' => $question,
            'selected_option_index' => $option, 'is_correct' => $correct, 'points_earned' => $correct ? 1000 : 0, 'response_time_ms' => $ms,
            'is_late' => false, 'ip_hash' => $net === null ? null : substr($net, 0, 16), 'blur_count' => $blur, 'hidden_ms' => $hiddenMs, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
