<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\GameEngineInterface;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaQuestionReport;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\GameEngineService;
use App\Events\Games\Trivia\TriviaQuestionClosed;
use App\Models\BaseModel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** La explicación llega a los jugadores solo con la pregunta cerrada, y los jugadores pueden reportar preguntas malas. */
class TriviaExplanationAndReportsTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private string $gameId;

    private User $player;

    private string $questionId;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Cache::flush();
        Queue::fake();

        $room = TriviaRoom::create(['code' => 'EX' . strtoupper(Str::random(4)), 'title' => 'Explicación', 'host_id' => '1', 'status' => 'waiting', 'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15]);
        TriviaQuestion::create(['question_text' => '¿Capital de Francia?', 'options' => ['París', 'Lyon'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => true, 'explanation' => 'París es la capital desde hace siglos.']);
        $this->player = User::factory()->create();
        app(JoinRoomAction::class)->execute((string) $room->id, (string) $this->player->id, 'Jugador');
        $this->gameId = app(StartGameAction::class)->execute((string) $room->id, null, [])->gameId;
        $this->questionId = (string) app(GameStateRepositoryInterface::class)->getCurrentQuestion($this->gameId)['question_id'];

        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        $this->player->assignRole('player');
    }

    public function test_a_player_who_answered_can_report_once_and_others_cannot() : void
    {
        $this->answer($this->player);
        $url = "/trivia-game/game/{$this->gameId}/report-question";
        $payload = ['question_id' => $this->questionId, 'reason' => 'wrong_answer', 'note' => 'Es Lyon'];

        $this->actingAs($this->player)->postJson($url, $payload)->assertOk()->assertJson(['success' => true, 'already_reported' => false]);
        $this->actingAs($this->player)->postJson($url, $payload)->assertOk()->assertJson(['already_reported' => true]);
        $this->assertSame(1, TriviaQuestionReport::query()->where('question_id', $this->questionId)->count());

        $outsider = User::factory()->create();
        $outsider->assignRole('player');
        $this->actingAs($outsider)->postJson($url, $payload)->assertForbidden();
        $this->actingAs($this->player)->postJson($url, ['question_id' => $this->questionId, 'reason' => 'inventado'])->assertStatus(422);
    }

    public function test_the_explanation_is_kept_server_side_and_revealed_only_on_close_with_extra_reading_time() : void
    {
        $current = app(GameStateRepositoryInterface::class)->getCurrentQuestion($this->gameId);
        $this->assertSame('París es la capital desde hace siglos.', $current['explanation']);

        Event::fake([TriviaQuestionClosed::class]);
        app(GameEngineInterface::class)->closeQuestion($this->gameId, $this->questionId, 'timeout');

        Event::assertDispatched(TriviaQuestionClosed::class, function(TriviaQuestionClosed $e) {
            $this->assertSame('París es la capital desde hace siglos.', $e->broadcastWith()['explanation']);
            $this->assertSame(config('trivia.game.reveal_seconds') + config('trivia.game.explanation_extra_seconds'), $e->revealSeconds);

            return true;
        });
        $this->assertSame((int) config('trivia.game.reveal_seconds'), GameEngineService::revealSecondsFor(null), 'sin explicación no se alarga la revelación');
    }

    private function answer(User $user) : void
    {
        DB::connection('pgsql_trivia')->table('trivia_answers')->insert([
            'id' => BaseModel::generateSnowflakeId(), 'game_id' => $this->gameId, 'player_id' => (string) $user->id, 'question_id' => $this->questionId,
            'selected_option_index' => 1, 'is_correct' => false, 'points_earned' => 0, 'response_time_ms' => 3000, 'is_late' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
