<?php

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\GameEngineInterface;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaPowerUpService;
use App\Events\Games\Trivia\TriviaQuestionClosed;
use App\Http\Middleware\RoleMiddleware;
use App\Jobs\Games\Trivia\AdvanceTriviaQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * Ciclo de vida de cada pregunta: abierta → cerrada (revelación) → siguiente.
 */
class TriviaQuestionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private string $gameId;

    /** @var array<int, User> */
    private array $players;

    private TriviaRoom $room;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        // Los jobs del ciclo (cierre por tiempo / avance tras revelar) se
        // verifican como despachos; no deben correr solos en la prueba.
        Queue::fake();
        $this->withoutMiddleware(RoleMiddleware::class);

        $this->room = TriviaRoom::create([
            'code' => 'LC' . strtoupper(Str::random(4)),
            'title' => 'Ciclo de pregunta',
            'host_id' => '1',
            'status' => 'waiting',
            'max_players' => 10,
            'question_count' => 2,
            'time_per_question' => 30,
        ]);

        foreach ([1, 2] as $n) {
            TriviaQuestion::create([
                'question_text' => "Pregunta {$n}",
                'options' => ['A', 'B', 'C', 'D'],
                'correct_option_index' => 2,
                'time_limit_seconds' => 15,
                'is_active' => true,
            ]);
        }

        $this->players = [User::factory()->create(), User::factory()->create()];
        $join = app(JoinRoomAction::class);
        foreach ($this->players as $i => $player) {
            $join->execute((string) $this->room->id, (string) $player->id, "Jugador {$i}");
        }

        $this->gameId = app(StartGameAction::class)->execute((string) $this->room->id, null, [])->gameId;
    }

    public function test_a_lost_counter_never_closes_early_it_falls_back_to_the_exact_check() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        usleep(350_000);
        $this->answer($this->players[0], $questionId, 2)->assertOk();
        \Illuminate\Support\Facades\Cache::flush(); // se pierde el contador y el total en caché

        $this->assertFalse(app(GameEngineInterface::class)->closeQuestionIfEveryoneAnswered($this->gameId, $questionId));
        $this->assertEmpty($this->currentQuestion()['closed_at_ms'] ?? null);
    }

    public function test_a_player_who_did_not_answer_gets_an_empty_result_and_a_stranger_gets_nothing() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        app(GameEngineInterface::class)->closeQuestion($this->gameId, $questionId, 'timeout');

        $this->myResult($this->players[1], $questionId)->assertOk()
            ->assertJsonPath('answered', false)->assertJsonPath('points_earned', 0)->assertJsonPath('correct_option_index', 2);

        $stranger = User::factory()->create();
        $this->myResult($stranger, $questionId)->assertNotFound();
        // Otra pregunta distinta de la activa tampoco se sirve.
        $this->myResult($this->players[0], 'otra-pregunta')->assertStatus(410);
    }

    public function test_advance_phase_sends_the_next_question_after_reveal() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        app(GameEngineInterface::class)->closeQuestion($this->gameId, $questionId, 'timeout');

        $this->runJob(new AdvanceTriviaQuestion($this->gameId, $questionId, AdvanceTriviaQuestion::PHASE_ADVANCE));

        $this->assertNotSame($questionId, (string) $this->currentQuestion()['question_id']);
    }

    public function test_answer_records_device_and_network_for_metrics() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        usleep(350_000);

        $this->actingAs($this->players[0])->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit Mobile/15E148 Safari'])
            ->postJson(route('trivia-games.game.answer', $this->gameId), [
                'question_id' => $questionId, 'selected_option_index' => 2, 'response_time_ms' => 400, 'network_type' => '3g',
            ])->assertOk();

        $row = \Illuminate\Support\Facades\DB::connection('pgsql_trivia')->table('trivia_answers')->where('game_id', $this->gameId)->first();
        $this->assertSame('mobile', $row->device);
        $this->assertSame('3g', $row->network_type);
        $this->assertSame(400, (int) $row->client_response_ms);
        $this->assertGreaterThanOrEqual(0, (int) $row->net_delay_ms);
    }

    public function test_answer_records_tab_focus_telemetry_and_survives_out_of_range_values() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        usleep(350_000);

        $this->actingAs($this->players[0])->postJson(route('trivia-games.game.answer', $this->gameId), [
            'question_id' => $questionId, 'selected_option_index' => 2, 'response_time_ms' => 400, 'blur_count' => 3, 'hidden_ms' => 4200,
        ])->assertOk();
        $this->actingAs($this->players[1])->postJson(route('trivia-games.game.answer', $this->gameId), [
            'question_id' => $questionId, 'selected_option_index' => 2, 'response_time_ms' => 400,
        ])->assertOk();

        $rows = \Illuminate\Support\Facades\DB::connection('pgsql_trivia')->table('trivia_answers')->where('game_id', $this->gameId)->get()->keyBy('player_id');
        $this->assertSame([3, 4200], [(int) $rows[(string) $this->players[0]->id]->blur_count, (int) $rows[(string) $this->players[0]->id]->hidden_ms]);
        $this->assertNull($rows[(string) $this->players[1]->id]->blur_count, 'sin dato no es «cero salidas»');
    }

    public function test_answers_and_power_ups_are_rejected_once_the_question_is_closed() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];

        $this->assertTrue(app(GameEngineInterface::class)->closeQuestion($this->gameId, $questionId, 'timeout'));

        usleep(350_000);
        $this->answer($this->players[0], $questionId, 2)->assertStatus(409);
        $this->actingAs($this->players[0])
            ->postJson(route('trivia-games.game.power-up', $this->gameId), ['type' => 'fifty_fifty'])
            ->assertStatus(409);
    }

    public function test_close_phase_waits_for_a_pending_extra_time_bonus() : void
    {
        Event::fake([TriviaQuestionClosed::class]);
        $current = $this->currentQuestion();
        $questionId = (string) $current['question_id'];

        // Simula que el tiempo base ya venció, pero un jugador sin responder
        // activó +5 s: el cierre debe esperar su plazo extendido.
        $current['server_timestamp_ms'] = microtime(true) * 1000 - 30_500;
        app(GameStateRepositoryInterface::class)->saveCurrentQuestion($this->gameId, $current);
        app(TriviaPowerUpService::class)->activateExtraTime($this->gameId, (string) $this->players[1]->id, $questionId);

        $job = (new AdvanceTriviaQuestion($this->gameId, $questionId))->withFakeQueueInteractions();
        $this->runJob($job);

        $job->assertReleased();
        Event::assertNotDispatched(TriviaQuestionClosed::class);

        // Vencido también el plazo extendido: ahora sí cierra.
        $current['server_timestamp_ms'] = microtime(true) * 1000 - 36_000;
        app(GameStateRepositoryInterface::class)->saveCurrentQuestion($this->gameId, $current);
        $this->runJob(new AdvanceTriviaQuestion($this->gameId, $questionId));

        Event::assertDispatched(TriviaQuestionClosed::class, fn ($e) => $e->reason === 'timeout');
    }

    public function test_close_question_is_idempotent() : void
    {
        Event::fake([TriviaQuestionClosed::class]);
        $questionId = (string) $this->currentQuestion()['question_id'];
        $engine = app(GameEngineInterface::class);

        $this->assertTrue($engine->closeQuestion($this->gameId, $questionId, 'timeout'));
        $this->assertFalse($engine->closeQuestion($this->gameId, $questionId, 'timeout'));
        $this->assertFalse($engine->closeQuestion($this->gameId, 'otra-pregunta', 'timeout'));

        Event::assertDispatchedTimes(TriviaQuestionClosed::class, 1);
    }

    public function test_each_player_gets_their_own_result_only_when_the_question_closes() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];

        usleep(350_000);
        $this->answer($this->players[0], $questionId, 2)->assertOk();

        // Con la pregunta abierta el resultado no se sirve: revelaría la respuesta correcta.
        $this->myResult($this->players[0], $questionId)->assertStatus(425)->assertJsonMissingPath('correct_option_index');

        // Al responder el último, la pregunta se cierra sola.
        $this->answer($this->players[1], $questionId, 1)->assertOk();

        $this->myResult($this->players[0], $questionId)->assertOk()
            ->assertJsonPath('answered', true)->assertJsonPath('is_correct', true)->assertJsonPath('correct_option_index', 2)
            ->assertJson(fn ($json) => $json->where('points_earned', fn ($p) => $p > 0)->where('current_score', fn ($s) => $s > 0)->etc());
        $this->myResult($this->players[1], $questionId)->assertOk()
            ->assertJsonPath('is_correct', false)->assertJsonPath('points_earned', 0);
    }

    public function test_fifty_fifty_is_applied_once_per_question_and_repeating_it_costs_nothing() : void
    {
        $participant = fn () => \App\Models\Games\Trivia\TriviaParticipant::where('room_id', $this->room->id)->where('user_id', (string) $this->players[0]->id);
        $participant()->update(['power_ups' => ['fifty_fifty' => 2], 'power_ups_used' => []]);

        $first = $this->actingAs($this->players[0])
            ->postJson(route('trivia-games.game.power-up', $this->gameId), ['type' => 'fifty_fifty'])->assertOk()->json('hidden_indexes');

        // Repetirlo (doble clic o intento de ver otro sorteo) devuelve las mismas opciones, sin gastar otro uso.
        for ($i = 0; $i < 5; $i++) {
            $again = $this->actingAs($this->players[0])
                ->postJson(route('trivia-games.game.power-up', $this->gameId), ['type' => 'fifty_fifty'])
                ->assertOk()->assertJsonPath('repeated', true);
            $this->assertSame($first, $again->json('hidden_indexes'));
        }

        $this->assertCount(2, $first);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::connection('pgsql_trivia')->table('trivia_powerup_uses')->where('game_id', $this->gameId)->count());
        $this->assertSame(1, (int) ($participant()->first()->power_ups_used['fifty_fifty'] ?? 0));
    }

    public function test_game_detail_does_not_leak_the_correct_answer_while_the_question_is_open() : void
    {
        $question = $this->currentQuestion();
        $questionId = (string) $question['question_id'];
        usleep(350_000);
        $this->answer($this->players[0], $questionId, 0)->assertOk();

        // Pregunta abierta: quien ya respondió (y tiene puntaje) no ve ni la pregunta ni su clave.
        $res = $this->actingAs($this->players[0])->get('/trivia/games/' . $this->gameId)->assertOk();
        $this->assertSame([], $res->viewData('page')['props']['questions']);

        // Partida terminada: el detalle completo vuelve a estar disponible.
        \App\Domains\Games\Trivia\Models\TriviaGame::whereKey($this->gameId)->update(['status' => 'finished']);
        $res = $this->actingAs($this->players[0])->get('/trivia/games/' . $this->gameId)->assertOk();
        $this->assertCount(1, $res->viewData('page')['props']['questions']);
        \App\Domains\Games\Trivia\Models\TriviaGame::whereKey($this->gameId)->update(['status' => 'playing']);

        // Cerrada: ya se reveló a la sala, así que sí aparece con su clave.
        app(GameEngineInterface::class)->closeQuestion($this->gameId, $questionId, 'timeout');
        $questions = $this->actingAs($this->players[0])->get('/trivia/games/' . $this->gameId)->viewData('page')['props']['questions'];
        $this->assertCount(1, $questions);
        $this->assertArrayHasKey('correct_option_index', $questions[0]);
    }

    public function test_last_answer_closes_question_with_reveal_instead_of_jumping_to_next() : void
    {
        Event::fake([TriviaQuestionClosed::class]);
        $current = $this->currentQuestion();
        $questionId = (string) $current['question_id'];

        usleep(350_000); // por encima del mínimo humano anti-bot
        $this->answer($this->players[0], $questionId, 2)
            ->assertOk()
            ->assertJson(['question_id' => $questionId, 'accepted' => true])
            // Nada que delate el resultado mientras otros siguen respondiendo.
            ->assertJsonMissingPath('is_correct')
            ->assertJsonMissingPath('correct_option_index')
            ->assertJsonMissingPath('points_earned')
            ->assertJsonMissingPath('current_score');
        Event::assertNotDispatched(TriviaQuestionClosed::class);

        $this->answer($this->players[1], $questionId, 1)->assertOk();

        Event::assertDispatched(TriviaQuestionClosed::class, function(TriviaQuestionClosed $e) use ($questionId) {
            return $e->questionId === $questionId
                && $e->correctOptionIndex === 2
                && $e->distribution === [0, 1, 1, 0]
                && $e->answeredCount === 2
                && $e->reason === 'all_answered';
        });

        // La siguiente pregunta llega después de la revelación, no en el acto.
        $this->assertSame($questionId, (string) $this->currentQuestion()['question_id']);
        Queue::assertPushed(AdvanceTriviaQuestion::class, fn ($job) => $job->phase === AdvanceTriviaQuestion::PHASE_ADVANCE
            && $job->questionId === $questionId);
    }

    public function test_only_registered_players_can_subscribe_to_the_live_channels() : void
    {
        $outsider = User::factory()->create();

        // El driver `log` de los tests aprueba cualquier suscripción, así que se ejecutan los
        // callbacks reales de routes/channels.php a través del verificador del broadcaster.
        $driver = Broadcast::driver();
        $verify = new ReflectionMethod($driver, 'verifyUserCanAccessChannel');
        $can = function(User $u, string $channel) use ($driver, $verify) : bool {
            $request = Request::create('/broadcasting/auth', 'POST');
            $request->setUserResolver(fn () => $u);

            try {
                // Autorizado = no lanza excepción (el driver `log` devuelve null al aprobar).
                $verify->invoke($driver, $request, $channel);

                return true;
            } catch (AccessDeniedHttpException) {
                return false;
            }
        };

        foreach (["trivia.room.{$this->room->id}", "trivia.game.{$this->gameId}"] as $channel) {
            $this->assertTrue($can($this->players[0], $channel), "Un inscrito debe poder suscribirse a {$channel}");
            $this->assertFalse($can($outsider, $channel), "Un ajeno no debe poder suscribirse a {$channel}");
        }
    }

    public function test_play_page_and_results_answer_404_to_users_who_are_not_registered() : void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get(route('trivia.play', $this->gameId))->assertNotFound();
        $this->actingAs($outsider)->get(route('trivia.play.results', $this->gameId))->assertNotFound();

        // Un jugador que abandonó la sala tampoco la mira.
        DB::connection('pgsql_trivia')->table('trivia_participants')
            ->where('room_id', (string) $this->room->id)->where('user_id', (string) $this->players[1]->id)->update(['status' => 'abandoned']);
        $this->actingAs($this->players[1])->get(route('trivia.play', $this->gameId))->assertNotFound();

        $this->actingAs($this->players[0])->get(route('trivia.play', $this->gameId))->assertOk();
    }

    public function test_play_page_does_not_leak_the_correct_answer_before_answering() : void
    {
        $this->actingAs($this->players[1])
            ->get(route('trivia.play', $this->gameId))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('myAnswer', null)
                ->where('reveal', null)
                ->missing('question.correctOptionIndex'));
    }

    public function test_play_page_restores_deadline_and_answer_after_reload_without_leaking_the_result() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];

        usleep(350_000);
        $this->answer($this->players[0], $questionId, 2)->assertOk();

        $this->actingAs($this->players[0])
            ->get(route('trivia.play', $this->gameId))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Games/Trivia/Play')
                ->where('question.id', $questionId)
                ->where('question.timeLimit', 30)
                ->has('question.deadlineMs')
                ->has('serverNowMs')
                ->where('myAnswer.selected_option_index', 2)
                ->missing('myAnswer.is_correct')
                ->missing('myAnswer.correct_option_index')
                ->where('reveal', null)
                // Los puntos de la pregunta aún abierta no se reflejan.
                ->where('score', 0));
    }

    public function test_play_page_shows_result_and_score_once_the_question_is_closed() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];

        usleep(350_000);
        $this->answer($this->players[0], $questionId, 2)->assertOk();
        app(GameEngineInterface::class)->closeQuestion($this->gameId, $questionId, 'timeout');

        $this->actingAs($this->players[0])
            ->get(route('trivia.play', $this->gameId))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('myAnswer.is_correct', true)
                ->where('myAnswer.correct_option_index', 2)
                ->where('reveal.correct_option_index', 2)
                ->where('reveal.distribution', [0, 0, 1, 0])
                ->where('score', fn ($score) => $score > 0));
    }

    public function test_power_up_use_is_recorded_for_metrics() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        \App\Models\Games\Trivia\TriviaParticipant::where('room_id', $this->room->id)->where('user_id', (string) $this->players[0]->id)
            ->update(['power_ups' => ['fifty_fifty' => 1], 'power_ups_used' => []]);

        $this->actingAs($this->players[0])
            ->postJson(route('trivia-games.game.power-up', $this->gameId), ['type' => 'fifty_fifty'])->assertOk();

        $use = \Illuminate\Support\Facades\DB::connection('pgsql_trivia')->table('trivia_powerup_uses')->where('game_id', $this->gameId)->first();
        $this->assertNotNull($use);
        $this->assertSame('fifty_fifty', $use->type);
        $this->assertSame('free', $use->source);
        $this->assertSame($questionId, (string) $use->question_id);
        $this->assertSame((string) $this->players[0]->id, (string) $use->user_id);
    }

    public function test_question_lifecycle_is_recorded_for_metrics() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        $pg = \Illuminate\Support\Facades\DB::connection('pgsql_trivia');

        $row = $pg->table('trivia_game_questions')->where('game_id', $this->gameId)->where('question_id', $questionId)->first();
        $this->assertNotNull($row, 'La pregunta enviada queda en trivia_game_questions');
        $this->assertSame(2, (int) $row->players_count);
        $this->assertFalse((bool) $row->is_closed);
        $this->assertSame(1, (int) $pg->table('trivia_questions')->where('id', $questionId)->value('times_used'));

        usleep(350_000);
        $this->answer($this->players[0], $questionId, 2)->assertOk();
        app(GameEngineInterface::class)->closeQuestion($this->gameId, $questionId, 'timeout');

        $row = $pg->table('trivia_game_questions')->where('game_id', $this->gameId)->where('question_id', $questionId)->first();
        $this->assertTrue((bool) $row->is_closed);
        $this->assertSame(1, (int) $row->answered_count);
        $this->assertSame(1, (int) $row->correct_count);
        $this->assertNotNull($row->question_duration_ms);
    }

    public function test_results_page_tells_free_rooms_apart_from_rooms_with_a_prize() : void
    {
        $this->actingAs($this->players[0])
            ->get(route('trivia.play.results', $this->gameId))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Games/Trivia/PlayResults')
                ->where('game.hasPrize', false)
                ->where('game.totalPlayers', fn ($n) => $n >= 0));

        $this->room->update(['prize_amount' => 50]);

        $this->actingAs($this->players[0])
            ->get(route('trivia.play.results', $this->gameId))
            ->assertInertia(fn ($page) => $page->where('game.hasPrize', true));
    }

    public function test_room_time_per_question_overrides_question_default_and_deadline_is_sent() : void
    {
        $current = $this->currentQuestion();

        $this->assertSame(30, (int) $current['time_limit_seconds']);

        Queue::assertPushed(AdvanceTriviaQuestion::class, fn ($job) => $job->phase === AdvanceTriviaQuestion::PHASE_CLOSE
            && $job->questionId === (string) $current['question_id']);
    }

    public function test_someone_not_enrolled_gets_a_404_not_a_403_when_answering() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];

        $this->answer(User::factory()->create(), $questionId, 1)->assertNotFound();
    }

    public function test_the_answer_confirmation_reports_how_many_have_answered_without_revealing_options() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        usleep(350_000);

        $first = $this->answer($this->players[0], $questionId, 2)->assertOk()->json();

        $this->assertSame(1, $first['answered_count']);
        $this->assertSame(count($this->players), $first['players']);
        // Solo números: nada de la opción elegida ni de la correcta.
        $this->assertArrayNotHasKey('is_correct', $first);
        $this->assertArrayNotHasKey('correct_option_index', $first);
        $this->assertArrayNotHasKey('distribution', $first);
    }

    public function test_the_early_close_check_skips_the_database_while_answers_are_still_missing() : void
    {
        $questionId = (string) $this->currentQuestion()['question_id'];
        usleep(350_000);
        $this->answer($this->players[0], $questionId, 2)->assertOk(); // la primera respuesta calcula el total y lo recuerda

        $pgsql = DB::connection('pgsql_trivia');
        $pgsql->enableQueryLog();
        $closed = app(GameEngineInterface::class)->closeQuestionIfEveryoneAnswered($this->gameId, $questionId);
        $queries = $pgsql->getQueryLog();
        $pgsql->disableQueryLog();

        $this->assertFalse($closed);
        $this->assertSame([], $queries, 'Con respuestas pendientes no debe tocar la base de datos.');

        // La última respuesta completa el contador y se confirma con la consulta exacta: cierra.
        $this->answer($this->players[1], $questionId, 1)->assertOk();
        $this->assertNotEmpty($this->currentQuestion()['closed_at_ms'] ?? null);
    }

    public function test_trivia_events_never_use_public_channels() : void
    {
        $dirs = [app_path('Events/Games/Trivia'), app_path('Domains/Games/Trivia/Events')];
        $offenders = [];
        foreach ($dirs as $dir) {
            foreach (glob($dir . '/*.php') as $file) {
                if (preg_match('/new\s+Channel\(/', (string) file_get_contents($file))) {
                    $offenders[] = basename($file);
                }
            }
        }

        $this->assertSame([], $offenders, 'Estos eventos de Trivia usan un canal público: las preguntas deben viajar por canales privados.');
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

    private function myResult(User $player, string $questionId)
    {
        return $this->actingAs($player)->getJson(route('trivia-games.game.my-result', $this->gameId) . '?question_id=' . $questionId);
    }

    private function runJob(AdvanceTriviaQuestion $job) : void
    {
        app()->call([$job, 'handle']);
    }
}
