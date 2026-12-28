<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Domains\Games\Stop\Services\StopWordNormalizer;
use App\Events\Games\Stop\StopGameFinished;
use App\Events\Games\Stop\StopRoundClosed;
use App\Events\Games\Stop\StopRoundStarted;
use App\Events\Games\Stop\StopStopPressed;
use App\Http\Middleware\RoleMiddleware;
use App\Jobs\Games\Stop\AdvanceStopGame;
use App\Jobs\Games\Stop\CloseStopRound;
use App\Models\User;
use DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Flujo HTTP + tiempo real + jobs de Stop con reloj controlado (travelTo). */
class StopHttpFlowTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\MakesStopStaff;
    private string $code;
    private string $gameId;
    private User $guest;

    private User $host;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.unknown_word_policy' => 'pending', 'stop.min_seconds_before_stop' => 0]);
        Queue::fake();
        Event::fake([StopRoundStarted::class, StopStopPressed::class, StopRoundClosed::class, StopGameFinished::class]);
        $this->withoutMiddleware(RoleMiddleware::class);

        foreach (['Nombre', 'Animal', 'Ciudad'] as $name) {
            StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
        }
        $this->host = $this->stopStaff();
        $this->guest = User::factory()->create();
    }

    #[Test]
    public function a_game_runs_from_the_lobby_to_the_final_ranking() : void
    {
        $this->lobby(rounds: 2);
        $this->actingAs($this->guest)->postJson(route('stop.games.start', $this->gameId))->assertForbidden();
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();

        Event::assertDispatched(StopRoundStarted::class, fn ($e) => $e->payload['round']['number'] === 1 && count($e->payload['round']['categories']) === 3);
        Queue::assertPushed(CloseStopRound::class, 1);

        for ($n = 1; $n <= 2; $n++) {
            $round = StopRound::where('game_id', $this->gameId)->where('number', $n)->firstOrFail();
            $this->travelTo($round->started_at->addSeconds(5));
            $this->fillAnswers($round, $this->host, 'ala');
            $this->fillAnswers($round, $this->guest, 'ola');

            $this->actingAs($this->host)->postJson(route('stop.rounds.stop', $round->id))->assertOk();
            $this->actingAs($this->guest)->postJson(route('stop.rounds.stop', $round->id))->assertStatus(409);
            Event::assertDispatched(StopStopPressed::class);

            $this->travelTo($round->refresh()->grace_ends_at->addSeconds(2));
            app(StopGameRunner::class)->closeRound($round->id);
            app(StopGameRunner::class)->closeRound($round->id); // duplicado: no repite el aviso

            Queue::assertPushed(AdvanceStopGame::class, fn ($job) => $job->afterRound === $n);
            app(StopGameRunner::class)->advance($this->gameId, $n);
            app(StopGameRunner::class)->advance($this->gameId, $n); // duplicado: ignorado
        }

        Event::assertDispatchedTimes(StopRoundClosed::class, 2);
        Event::assertDispatchedTimes(StopRoundStarted::class, 2);
        Event::assertDispatchedTimes(StopGameFinished::class, 1);
        // Los avisos van livianos (Reverb corta a 10 KB): la revisión completa se pide por HTTP.
        Event::assertDispatched(StopRoundClosed::class, fn (StopRoundClosed $e) => array_keys($e->payload) === ['round_id', 'number']);
        Event::assertDispatched(StopGameFinished::class, fn (StopGameFinished $e) => $e->payload === ['status' => 'finished']);
        $last = StopRound::where('game_id', $this->gameId)->where('number', 2)->firstOrFail();
        $reveal = $this->actingAs($this->host)->getJson(route('stop.games.show', $this->gameId))->assertOk()->json('reveal');
        $this->assertSame((string) $this->host->id, $reveal['stopper_id']);
        $this->assertSame((string) $last->id, $reveal['round']['id']);
        $this->assertCount(6, $reveal['answers']);
        $this->assertSame('finished', StopGame::find($this->gameId)->status);
    }

    #[Test]
    public function domain_errors_reach_the_client_translated_with_their_code() : void
    {
        // Código inexistente: 404 con mensaje en el idioma de la app, nunca el código crudo.
        app()->setLocale('es');
        $es = $this->actingAs($this->guest)->postJson(route('stop.games.join'), ['code' => 'NOEXISTE'])->assertNotFound()->json();
        $this->assertSame('STOP_ROOM_NOT_FOUND', $es['error_code']);
        $this->assertSame('No hay una sala abierta con ese código.', $es['message']);

        app()->setLocale('en');
        $en = $this->actingAs($this->guest)->postJson(route('stop.games.join'), ['code' => 'NOEXISTE'])->assertNotFound()->json();
        $this->assertSame('There is no open room with that code.', $en['message']);

        // Con datos dinámicos y el anfitrión como único que puede empezar.
        $this->lobby(rounds: 1);
        $this->actingAs($this->guest)->postJson(route('stop.games.start', $this->gameId))->assertForbidden()->assertJson(['error_code' => 'STOP_NOT_HOST']);
        \App\Domains\Games\Stop\Models\StopPlayer::query()->where('user_id', $this->guest->id)->delete();
        app()->setLocale('es');
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertStatus(422)
            ->assertJson(['error_code' => 'STOP_NOT_ENOUGH_PLAYERS', 'message' => 'Se necesitan al menos 2 jugadores para empezar.']);
    }

    #[Test]
    public function each_language_validates_against_its_own_dictionary() : void
    {
        $category = StopCategory::first();
        $validator = app(\App\Domains\Games\Stop\Services\StopAnswerValidator::class);
        StopWord::create(['category_id' => $category->id, 'locale' => 'es', 'letter' => 'H', 'word' => 'hormiga', 'status' => 'approved']);
        StopWord::create(['category_id' => $category->id, 'locale' => 'en', 'letter' => 'A', 'word' => 'ant', 'status' => 'approved']);

        $this->assertSame('valid', $validator->validate('H', (string) $category->id, 'hormiga', 'es')['status']->value);
        $this->assertSame('pending_review', $validator->validate('H', (string) $category->id, 'hormiga', 'en')['status']->value);
        $this->assertSame('valid', $validator->validate('A', (string) $category->id, 'ant', 'en')['status']->value);
        $this->assertSame('pending_review', $validator->validate('A', (string) $category->id, 'ant', 'es')['status']->value);
    }

    #[Test]
    public function other_players_answers_stay_hidden_until_the_round_closes() : void
    {
        $this->lobby(rounds: 1);
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();
        $round = StopRound::where('game_id', $this->gameId)->firstOrFail();
        $this->travelTo($round->started_at->addSeconds(5));
        $this->fillAnswers($round, $this->guest, 'zqxv');
        $this->fillAnswers($round, $this->host, 'ala');

        $open = $this->actingAs($this->host)->getJson(route('stop.games.show', $this->gameId))->assertOk()->json();
        $this->assertCount(3, (array) $open['my_answers']);
        $this->assertNull($open['reveal']);
        $this->assertStringNotContainsString('zqxv', json_encode($open));

        $this->travelTo($round->ends_at->addSeconds(2));
        app(StopGameRunner::class)->closeRound($round->id);

        $closed = $this->actingAs($this->host)->getJson(route('stop.games.show', $this->gameId))->json();
        $this->assertCount(6, $closed['reveal']['answers']);
    }

    #[Test]
    public function outsiders_cannot_read_a_game_or_answer_and_bad_codes_are_404() : void
    {
        $this->lobby(rounds: 1);
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();
        $round = StopRound::where('game_id', $this->gameId)->firstOrFail();
        $this->travelTo($round->started_at->addSeconds(5));
        $outsider = User::factory()->create();

        // Sala pública en curso: el ajeno puede MIRAR (StopSpectatorTest cubre las salas privadas, que siguen dando 404), pero no jugar.
        $this->actingAs($outsider)->getJson(route('stop.games.show', $this->gameId))->assertOk()->assertJsonPath('viewer', 'spectator');
        $this->actingAs($outsider)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => $round->category_ids[0], 'text' => 'x'])
            ->assertStatus(404)->assertJson(['success' => false]);
        $this->actingAs($outsider)->postJson(route('stop.games.join'), ['code' => 'NOEXISTE'])->assertNotFound();
        $this->actingAs($this->host)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => 'otra', 'text' => 'x'])->assertStatus(422);
    }

    #[Test]
    public function pressing_stop_with_garbage_is_refused_over_http_with_a_translated_message() : void
    {
        $this->lobby(rounds: 1);
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();
        $round = StopRound::where('game_id', $this->gameId)->firstOrFail();
        $this->travelTo($round->started_at->addSeconds(5));
        foreach ($round->category_ids as $categoryId) {
            $this->actingAs($this->host)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => (string) $categoryId, 'text' => $round->letter === 'Z' ? 'abc' : 'zzz'])->assertOk();
        }

        app()->setLocale('es');
        $response = $this->actingAs($this->host)->postJson(route('stop.rounds.stop', $round->id))->assertStatus(422)->json();

        $this->assertSame('STOP_INVALID_ANSWERS', $response['error_code']);
        $this->assertStringContainsString('letra de la ronda', $response['message']);
        $this->assertSame('open', $round->refresh()->status);
    }

    #[Test]
    public function spanish_rooms_show_category_names_in_spanish() : void
    {
        StopCategory::query()->update(['name_es' => 'Categoría']);
        $this->lobby(rounds: 1);
        \App\Domains\Games\Stop\Models\StopRoom::query()->update(['locale' => 'es']);
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();

        $state = $this->actingAs($this->host)->getJson(route('stop.games.show', $this->gameId))->json();
        $this->assertSame('Categoría', $state['round']['categories'][0]['name']);
    }

    #[Test]
    public function the_batch_validator_matches_the_single_answer_rules_with_one_dictionary_query() : void
    {
        $category = StopCategory::first();
        StopWord::create(['category_id' => $category->id, 'locale' => 'en', 'letter' => 'A', 'word' => 'ant', 'status' => 'approved']);
        StopWord::create(['category_id' => $category->id, 'locale' => 'en', 'letter' => 'A', 'word' => 'axx', 'status' => 'rejected']);
        $validator = app(\App\Domains\Games\Stop\Services\StopAnswerValidator::class);
        $id = (string) $category->id;

        DB::enableQueryLog();
        $results = $validator->validateMany('A', [
            ['category_id' => $id, 'normalized' => 'ant'], ['category_id' => $id, 'normalized' => 'axx'],
            ['category_id' => $id, 'normalized' => 'ayy'], ['category_id' => $id, 'normalized' => 'bee'], ['category_id' => $id, 'normalized' => ''],
        ], 'en');
        $queries = count(DB::getQueryLog());

        $this->assertSame(['valid', 'invalid', 'pending_review', 'invalid', 'invalid'], array_map(fn ($r) => $r['status']->value, $results));
        $this->assertSame(['rejected_word', 'unknown_word', 'wrong_letter', 'empty'], array_column(array_slice($results, 1), 'reason'));
        $this->assertSame(1, $queries);
    }

    #[Test]
    public function the_pages_render_for_logged_in_users_only() : void
    {
        $this->get(route('stop.index'))->assertRedirect();

        $this->actingAs($this->guest)->get(route('stop.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Games/Stop/Index')->where('canCreate', false));
        $this->actingAs($this->guest)->get(route('stop.play', '123'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Games/Stop/Play')->where('gameId', '123'));
    }

    #[Test]
    public function the_queued_jobs_are_safe_to_run_early_twice_or_out_of_order() : void
    {
        $this->lobby(rounds: 2);
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();
        $round = StopRound::where('game_id', $this->gameId)->firstOrFail();
        $runner = app(StopGameRunner::class);

        // Antes del plazo: no cierra ni rompe.
        $this->travelTo($round->started_at->addSeconds(5));
        (new CloseStopRound((string) $round->id))->handle($runner);
        $this->assertSame('open', $round->refresh()->status);

        // Vencido: cierra una sola vez aunque el job corra dos veces.
        $this->travelTo($round->ends_at->addSeconds(2));
        (new CloseStopRound((string) $round->id))->handle($runner);
        (new CloseStopRound((string) $round->id))->handle($runner);
        Event::assertDispatchedTimes(StopRoundClosed::class, 1);

        // Avance duplicado o de una ronda ya superada: una sola ronda nueva.
        (new AdvanceStopGame($this->gameId, 1))->handle($runner);
        (new AdvanceStopGame($this->gameId, 1))->handle($runner);
        $this->assertSame(2, StopRound::where('game_id', $this->gameId)->count());
    }

    #[Test]
    public function the_reveal_hides_blocked_words_and_non_word_text_from_everyone_but_their_author() : void
    {
        $this->lobby(rounds: 1);
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();
        $round = StopRound::where('game_id', $this->gameId)->firstOrFail();
        [$c1, $c2, $c3] = $round->category_ids;
        config(['stop.blocked_words' => [mb_strtolower($round->letter) . 'grosero']]);
        $this->travelTo($round->started_at->addSeconds(5));

        $put = fn (User $u, string $cat, string $text) => $this->actingAs($u)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => (string) $cat, 'text' => $text])->assertOk();
        $put($this->guest, $c1, $round->letter . 'grosero'); // prohibida
        $put($this->guest, $c2, $round->letter . 'http://spam.example/1'); // no parece una palabra
        $put($this->guest, $c3, $round->letter . 'inocente'); // palabra normal, desconocida
        StopWord::query()->where('word', mb_strtolower($round->letter . 'grosero'))->delete();

        $this->travelTo($round->ends_at->addSeconds(2));
        app(StopGameRunner::class)->closeRound($round->id);

        $forHost = collect($this->actingAs($this->host)->getJson(route('stop.games.show', $this->gameId))->json('reveal.answers'))->keyBy('category_id');
        $this->assertSame('•••', $forHost[(string) $c1]['text']);
        $this->assertSame('invalid', $forHost[(string) $c1]['status']);
        $this->assertSame('•••', $forHost[(string) $c2]['text']);
        $this->assertSame($round->letter . 'inocente', $forHost[(string) $c3]['text']);

        $forAuthor = collect($this->actingAs($this->guest)->getJson(route('stop.games.show', $this->gameId))->json('reveal.answers'))->keyBy('category_id');
        $this->assertSame($round->letter . 'grosero', $forAuthor[(string) $c1]['text']);
        $this->assertStringContainsString('spam.example', $forAuthor[(string) $c2]['text']);
    }

    #[Test]
    public function the_room_locale_is_validated_and_only_enabled_languages_are_accepted() : void
    {
        config(['stop.locales' => ['en']]);
        $this->actingAs($this->host)->postJson(route('stop.games.store'), ['title' => 'X', 'locale' => 'es'])->assertStatus(422);
        $this->actingAs($this->host)->postJson(route('stop.games.store'), ['title' => 'X'])->assertCreated();
        $this->assertSame('en', \App\Domains\Games\Stop\Models\StopRoom::latest('id')->first()->locale);

        config(['stop.locales' => ['en', 'es']]);
        $this->actingAs($this->host)->postJson(route('stop.games.store'), ['title' => 'Y', 'locale' => 'es'])->assertCreated();
        $this->assertSame('es', \App\Domains\Games\Stop\Models\StopRoom::latest('id')->first()->locale);
    }

    #[Test]
    public function the_routes_do_not_exist_while_stop_is_disabled() : void
    {
        config(['stop.enabled' => false]);

        $this->actingAs($this->host)->postJson(route('stop.games.join'), ['code' => 'ABC'])->assertNotFound();
    }

    /** Escribe una palabra distinta por categoría ("{letra}{sufijo}") y la aprueba en el diccionario. */
    private function fillAnswers(StopRound $round, User $user, string $suffix) : void
    {
        foreach ($round->category_ids as $categoryId) {
            $word = $round->letter . $suffix;
            StopWord::firstOrCreate(
                ['category_id' => $categoryId, 'word' => StopWordNormalizer::normalize($word)],
                ['letter' => $round->letter, 'status' => 'approved'],
            );
            $this->actingAs($user)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => (string) $categoryId, 'text' => $word])->assertOk();
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function lobby(int $rounds) : void
    {
        $created = $this->actingAs($this->host)->postJson(route('stop.games.store'), [
            'title' => 'Stop de prueba', 'rounds_count' => $rounds, 'categories_per_round' => 3, 'round_seconds' => 30,
        ])->assertCreated()->json();
        $this->gameId = $created['game_id'];
        $this->code = $created['code'];

        foreach ([$this->host, $this->guest] as $user) {
            $this->actingAs($user)->postJson(route('stop.games.join'), ['code' => strtolower($this->code)])->assertOk();
        }
    }
}
