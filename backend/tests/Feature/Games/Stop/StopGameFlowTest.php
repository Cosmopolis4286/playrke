<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Models\User;
use Carbon\CarbonImmutable;
use DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Partida completa de Stop con el reloj inyectado (sin dormir). */
class StopGameFlowTest extends TestCase
{
    use RefreshDatabase;
    /** @var array<int, StopCategory> */
    private array $categories;
    private StopRoom $room;

    private CarbonImmutable $t0;
    /** @var array<int, User> */
    private array $users;

    protected function setUp() : void
    {
        parent::setUp();
        $this->t0 = CarbonImmutable::parse('2027-01-10 12:00:00');
        config(['stop.unknown_word_policy' => 'pending', 'stop.countdown_seconds' => 3, 'stop.min_seconds_before_stop' => 0]);
    }

    #[Test]
    public function a_full_round_with_stop_validates_and_scores_each_player() : void
    {
        [$game, $round] = $this->startedGame();
        [$a, $b] = $this->users;
        $letter = $round->letter;
        [$c1, $c2] = $round->category_ids;
        $this->seedWords($round, ['A' => "{$letter}ala", 'B' => "{$letter}ola", 'shared' => "{$letter}ata"]);

        $open = $this->t0->addSeconds(3);
        $rounds = app(StopRoundService::class);

        $rounds->saveAnswer($round->id, (string) $a->id, $c1, "{$letter}ala", $open->addSeconds(5));
        $rounds->saveAnswer($round->id, (string) $a->id, $c2, "{$letter}ata", $open->addSeconds(6));
        $rounds->saveAnswer($round->id, (string) $b->id, $c1, "{$letter}ola", $open->addSeconds(7));
        $rounds->saveAnswer($round->id, (string) $b->id, $c2, "{$letter}ata", $open->addSeconds(8));

        $stopped = $rounds->pressStop($round->id, (string) $a->id, $open->addSeconds(10));
        $this->assertSame((string) $a->id, (string) $stopped->stopped_by_user_id);

        // Margen de gracia: B puede corregir su respuesta hasta 5 s después.
        $rounds->saveAnswer($round->id, (string) $b->id, $c1, "{$letter}ola", $open->addSeconds(14));

        $this->closeAndAssert($round->id, $open->addSeconds(15), $a, $b);
    }

    #[Test]
    public function a_game_needs_enough_players_and_categories() : void
    {
        $this->makeRoom();
        $games = app(StopGameService::class);
        $game = $games->createGame($this->room);
        $games->join($game, (string) User::factory()->create()->id);

        $this->expectException(StopException::class);
        $this->expectExceptionMessage('STOP_NOT_ENOUGH_PLAYERS');
        $games->start($game, $this->t0);
    }

    #[Test]
    public function a_game_nobody_answers_is_cancelled_after_the_configured_idle_rounds() : void
    {
        config(['stop.afk_rounds' => 2]);
        [$game, $round] = $this->startedGame(roundsCount: 5);
        $games = app(StopGameService::class);
        $rounds = app(StopRoundService::class);

        $rounds->closeRound($round->id, CarbonImmutable::instance($round->ends_at)->addSecond());
        $round = $games->advance($game, CarbonImmutable::instance($round->ends_at)->addSeconds(2));
        $this->assertNotNull($round, 'una ronda sin respuestas aún no cancela');

        $rounds->closeRound($round->id, CarbonImmutable::instance($round->ends_at)->addSecond());
        $this->assertNull($games->advance($game, CarbonImmutable::instance($round->ends_at)->addSeconds(2)));

        $this->assertSame('cancelled', $game->refresh()->status);
        $this->assertSame('cancelled', StopRoom::find($game->room_id)->status);
    }

    #[Test]
    public function a_game_that_runs_out_of_categories_mid_game_finishes_instead_of_getting_stuck() : void
    {
        config(['stop.afk_rounds' => 0]);
        [$game, $round] = $this->startedGame(roundsCount: 5);
        $games = app(StopGameService::class);
        $rounds = app(StopRoundService::class);
        [$a] = $this->users;
        $rounds->saveAnswer($round->id, (string) $a->id, $round->category_ids[0], "{$round->letter}ala", CarbonImmutable::instance($round->started_at)->addSecond());
        $rounds->closeRound($round->id, CarbonImmutable::instance($round->ends_at)->addSecond());

        StopCategory::query()->update(['is_active' => false]);

        $this->assertNull($games->advance($game, CarbonImmutable::instance($round->ends_at)->addSeconds(2)));
        $this->assertSame('finished', $game->refresh()->status);
        $this->assertNotNull(StopPlayer::where('user_id', $a->id)->value('position'));
    }

    #[Test]
    public function a_single_answer_keeps_the_game_alive_and_the_check_can_be_switched_off() : void
    {
        config(['stop.afk_rounds' => 2]);
        [$game, $round] = $this->startedGame(roundsCount: 5);
        $games = app(StopGameService::class);
        $rounds = app(StopRoundService::class);
        [$a] = $this->users;

        $rounds->closeRound($round->id, CarbonImmutable::instance($round->ends_at)->addSecond());
        $round = $games->advance($game, CarbonImmutable::instance($round->ends_at)->addSeconds(2));
        $rounds->saveAnswer($round->id, (string) $a->id, $round->category_ids[0], "{$round->letter}ala", CarbonImmutable::instance($round->started_at)->addSecond());
        $rounds->closeRound($round->id, CarbonImmutable::instance($round->ends_at)->addSecond());

        $this->assertNotNull($games->advance($game, CarbonImmutable::instance($round->ends_at)->addSeconds(2)));
        $this->assertSame('playing', $game->refresh()->status);

        config(['stop.afk_rounds' => 0]);
        [$game2, $r2] = $this->startedGame(roundsCount: 5);
        for ($i = 0; $i < 3; $i++) {
            $rounds->closeRound($r2->id, CarbonImmutable::instance($r2->ends_at)->addSecond());
            $r2 = $games->advance($game2, CarbonImmutable::instance($r2->ends_at)->addSeconds(2));
            $this->assertNotNull($r2, 'con el control apagado la partida sigue');
        }
    }

    #[Test]
    public function an_unknown_word_written_by_two_players_is_valid_and_still_goes_to_the_vote_queue() : void
    {
        [, $round] = $this->startedGame();
        [$a, $b] = $this->users;
        $rounds = app(StopRoundService::class);
        $open = $this->t0->addSeconds(3);
        [$c1, $c2] = $round->category_ids;

        // c1: los dos escriben la misma palabra que el diccionario no conoce. c2: solo A escribe otra desconocida.
        foreach ([$a, $b] as $user) {
            $rounds->saveAnswer($round->id, (string) $user->id, $c1, "{$round->letter}ultima", $open->addSecond());
        }
        $rounds->saveAnswer($round->id, (string) $a->id, $c2, "{$round->letter}rara", $open->addSecond());
        $rounds->closeRound($round->id, $open->addSeconds(61));

        $shared = StopAnswer::where(['round_id' => $round->id, 'category_id' => $c1])->get();
        $this->assertCount(2, $shared);
        foreach ($shared as $answer) {
            $this->assertSame(StopAnswerStatus::VALID->value, $answer->status);
            $this->assertSame('unknown_word_consensus', $answer->reason);
            $this->assertSame(50, $answer->points); // misma palabra: compartida
        }
        $alone = StopAnswer::where(['round_id' => $round->id, 'category_id' => $c2])->sole();
        $this->assertSame(StopAnswerStatus::PENDING_REVIEW->value, $alone->status);
        $this->assertSame(0, $alone->points);
        // Las dos quedan en la cola de votación del diccionario.
        $this->assertSame(2, StopWord::where('status', 'pending')->count());
    }

    #[Test]
    public function answers_are_rejected_before_the_countdown_ends_and_after_the_deadline() : void
    {
        [, $round] = $this->startedGame();
        [$a] = $this->users;
        $rounds = app(StopRoundService::class);
        $category = $round->category_ids[0];

        foreach ([$this->t0->addSecond(), $this->t0->addSeconds(3 + 60 + 1)] as $when) {
            try {
                $rounds->saveAnswer($round->id, (string) $a->id, $category, "{$round->letter}ala", $when);
                $this->fail('Debió rechazar la respuesta fuera de plazo');
            } catch (StopException $e) {
                $this->assertSame(409, $e->httpStatus());
            }
        }
    }

    #[Test]
    public function closing_a_round_updates_answers_in_batches_not_one_by_one() : void
    {
        [, $round] = $this->startedGame();
        $rounds = app(StopRoundService::class);
        $open = $this->t0->addSeconds(3);
        foreach ($this->users as $user) {
            foreach ($round->category_ids as $categoryId) {
                $rounds->saveAnswer($round->id, (string) $user->id, (string) $categoryId, "{$round->letter}comun", $open->addSecond());
            }
        }

        $updates = 0;
        DB::listen(function($query) use (&$updates) : void {
            if (str_starts_with(strtolower($query->sql), 'update `stop_answers`') || str_starts_with(strtolower($query->sql), 'update "stop_answers"')) {
                $updates++;
            }
        });
        $rounds->closeRound($round->id, $open->addSeconds(61));

        $answers = StopAnswer::where('round_id', $round->id)->get();
        $this->assertCount(2 * count($round->category_ids), $answers);
        $this->assertSame(1, $updates, 'todas comparten estado, motivo y puntos: un solo UPDATE');
        $this->assertSame([50], $answers->pluck('points')->unique()->values()->all());
    }

    #[Test]
    public function closing_early_is_rejected_and_closing_twice_is_idempotent() : void
    {
        [, $round] = $this->startedGame();
        [$a, $b] = $this->users;
        $rounds = app(StopRoundService::class);
        $open = $this->t0->addSeconds(3);
        $rounds->saveAnswer($round->id, (string) $a->id, $round->category_ids[0], "{$round->letter}ala", $open->addSeconds(2));

        try {
            $rounds->closeRound($round->id, $open->addSeconds(30));
            $this->fail('Cerrar antes del plazo debería rechazarse');
        } catch (StopException $e) {
            $this->assertSame(409, $e->httpStatus());
        }

        $first = $rounds->closeRound($round->id, $open->addSeconds(61));
        $totalAfterFirst = StopPlayer::where('user_id', $a->id)->value('total_score');
        $second = $rounds->closeRound($round->id, $open->addSeconds(90));

        $this->assertSame($first['totals'], $second['totals']);
        $this->assertSame($totalAfterFirst, StopPlayer::where('user_id', $a->id)->value('total_score'));
    }

    #[Test]
    public function consensus_needs_a_wordlike_text_and_can_be_switched_off() : void
    {
        [, $round] = $this->startedGame();
        [$a, $b] = $this->users;
        $rounds = app(StopRoundService::class);
        $open = $this->t0->addSeconds(3);
        [$c1, $c2] = $round->category_ids;

        foreach ([$a, $b] as $user) {
            $rounds->saveAnswer($round->id, (string) $user->id, $c1, "{$round->letter}1234", $open->addSecond()); // con números: no es palabra
        }
        $rounds->closeRound($round->id, $open->addSeconds(61));
        $this->assertSame([StopAnswerStatus::PENDING_REVIEW->value], StopAnswer::where(['round_id' => $round->id, 'category_id' => $c1])->pluck('status')->unique()->all());
        $this->assertSame(0, StopWord::count(), 'tampoco entra a la cola');

        config(['stop.unknown_word_consensus_min' => 0]);
        [, $round2] = $this->startedGame();
        [$c, $d] = $this->users;
        foreach ([$c, $d] as $user) {
            $rounds->saveAnswer($round2->id, (string) $user->id, $round2->category_ids[0], "{$round2->letter}ultima", CarbonImmutable::instance($round2->started_at)->addSecond());
        }
        $rounds->closeRound($round2->id, CarbonImmutable::instance($round2->ends_at)->addSecond());
        $this->assertSame([StopAnswerStatus::PENDING_REVIEW->value], StopAnswer::where('round_id', $round2->id)->pluck('status')->unique()->all());
    }

    #[Test]
    public function joining_is_limited_to_waiting_games_with_capacity() : void
    {
        $this->makeRoom(maxPlayers: 1);
        $games = app(StopGameService::class);
        $game = $games->createGame($this->room);
        $games->join($game, (string) User::factory()->create()->id);

        $this->expectException(StopException::class);
        $this->expectExceptionMessage('STOP_ROOM_FULL');
        $games->join($game, (string) User::factory()->create()->id);
    }

    #[Test]
    public function only_the_first_stop_wins_and_it_needs_every_category_filled() : void
    {
        [, $round] = $this->startedGame();
        [$a, $b] = $this->users;
        [$c1, $c2] = $round->category_ids;
        $open = $this->t0->addSeconds(3);
        $rounds = app(StopRoundService::class);

        $rounds->saveAnswer($round->id, (string) $a->id, $c1, "{$round->letter}ala", $open->addSecond());

        try {
            $rounds->pressStop($round->id, (string) $a->id, $open->addSeconds(2));
            $this->fail('STOP con una categoría vacía debería rechazarse');
        } catch (StopException $e) {
            $this->assertSame(422, $e->httpStatus());
        }

        foreach ([$a, $b] as $user) {
            foreach ([$c1, $c2] as $category) {
                $rounds->saveAnswer($round->id, (string) $user->id, $category, "{$round->letter}x", $open->addSeconds(3));
            }
        }
        $rounds->pressStop($round->id, (string) $a->id, $open->addSeconds(4));

        $this->expectException(StopException::class);
        $this->expectExceptionMessage('STOP_ALREADY_STOPPED');
        $rounds->pressStop($round->id, (string) $b->id, $open->addSeconds(4));
    }

    #[Test]
    public function stop_cannot_be_pressed_before_the_minimum_time_and_works_after_it() : void
    {
        config(['stop.min_seconds_before_stop' => 8]);
        [$game, $round] = $this->startedGame();
        $rounds = app(StopRoundService::class);
        $a = StopPlayer::query()->where('game_id', $game->id)->firstOrFail();
        foreach ($round->category_ids as $categoryId) {
            $rounds->saveAnswer($round->id, (string) $a->user_id, (string) $categoryId, "{$round->letter}x", $round->started_at->addSeconds(1));
        }

        try {
            $rounds->pressStop($round->id, (string) $a->user_id, $round->started_at->addSeconds(7));
            $this->fail('STOP antes del mínimo no debería pasar.');
        } catch (StopException $e) {
            $this->assertSame('STOP_TOO_EARLY', $e->errorCode());
        }

        $this->assertSame('stopped', $rounds->pressStop($round->id, (string) $a->user_id, $round->started_at->addSeconds(8))->status);
    }

    #[Test]
    public function stop_is_refused_with_an_answer_that_is_surely_invalid_but_allowed_with_unknown_words() : void
    {
        config(['stop.min_seconds_before_stop' => 0]);
        [$game, $round] = $this->startedGame();
        $rounds = app(StopRoundService::class);
        $a = StopPlayer::query()->where('game_id', $game->id)->firstOrFail();
        $at = $round->started_at->addSeconds(1);
        [$first, $second] = $round->category_ids;

        foreach ($round->category_ids as $categoryId) {
            $rounds->saveAnswer($round->id, (string) $a->user_id, (string) $categoryId, "{$round->letter}palabranueva", $at);
        }
        // Otra letra: basura segura para cortar la ronda a los demás.
        $rounds->saveAnswer($round->id, (string) $a->user_id, (string) $first, $round->letter === 'zzz' ? 'abc' : 'zzz', $at);

        try {
            $rounds->pressStop($round->id, (string) $a->user_id, $at);
            $this->fail('STOP con una respuesta de otra letra no debería pasar.');
        } catch (StopException $e) {
            $this->assertSame('STOP_INVALID_ANSWERS', $e->errorCode());
        }

        // Una palabra que el diccionario rechazó tampoco sirve.
        StopWord::create(['category_id' => $first, 'letter' => $round->letter, 'word' => mb_strtolower("{$round->letter}veto"), 'status' => 'rejected']);
        $rounds->saveAnswer($round->id, (string) $a->user_id, (string) $first, "{$round->letter}veto", $at);
        $this->assertSame('STOP_INVALID_ANSWERS', $this->stopError($rounds, $round->id, (string) $a->user_id, $at));

        // Con palabras desconocidas (el diccionario es corto) sí puede cortar.
        $rounds->saveAnswer($round->id, (string) $a->user_id, (string) $first, "{$round->letter}nuevisima", $at);
        $this->assertSame('stopped', $rounds->pressStop($round->id, (string) $a->user_id, $at)->status);
    }

    #[Test]
    public function the_accept_policy_scores_unknown_words_but_the_dictionary_still_rejects_vetoed_ones() : void
    {
        config(['stop.unknown_word_policy' => 'accept']);
        [, $round] = $this->startedGame();
        [$a] = $this->users;
        $rounds = app(StopRoundService::class);
        $open = $this->t0->addSeconds(3);
        [$c1, $c2] = $round->category_ids;

        StopWord::create(['category_id' => $c2, 'letter' => $round->letter, 'word' => mb_strtolower("{$round->letter}veto"), 'status' => 'rejected']);
        $rounds->saveAnswer($round->id, (string) $a->id, $c1, "{$round->letter}nueva", $open->addSecond());
        $rounds->saveAnswer($round->id, (string) $a->id, $c2, "{$round->letter}veto", $open->addSecond());
        $rounds->closeRound($round->id, $open->addSeconds(61));

        $answers = StopAnswer::where('round_id', $round->id)->get()->keyBy('category_id');
        $this->assertSame(StopAnswerStatus::VALID->value, $answers[$c1]->status);
        $this->assertSame(150, $answers[$c1]->points);
        $this->assertSame(0, $answers[$c2]->points);
    }

    #[Test]
    public function the_game_advances_through_every_round_and_ranks_the_players() : void
    {
        [$game, $round] = $this->startedGame(roundsCount: 2);
        [$a, $b] = $this->users;
        $games = app(StopGameService::class);
        $rounds = app(StopRoundService::class);
        $letters = [];

        for ($n = 1; $n <= 2; $n++) {
            $letters[] = $round->letter;
            $start = CarbonImmutable::instance($round->started_at);
            $this->seedWords($round, ['A' => "{$round->letter}ala"]);
            $rounds->saveAnswer($round->id, (string) $a->id, $round->category_ids[0], "{$round->letter}ala", $start->addSecond());
            $rounds->closeRound($round->id, CarbonImmutable::instance($round->ends_at)->addSecond());
            $round = $games->advance($game, CarbonImmutable::instance($round->ends_at)->addSeconds(2));
        }

        $this->assertNull($round, 'tras la última ronda la partida termina');
        $this->assertCount(2, array_unique($letters), 'las letras no se repiten');
        $this->assertSame('finished', $game->refresh()->status);
        $this->assertSame(1, StopPlayer::where('user_id', $a->id)->value('position'));
        $this->assertSame(2, StopPlayer::where('user_id', $b->id)->value('position'));
    }

    #[Test]
    public function the_last_word_still_counts_if_it_arrives_within_the_latency_grace() : void
    {
        config(['stop.answer_latency_grace_ms' => 800]);
        [, $round] = $this->startedGame();
        [$a] = $this->users;
        $rounds = app(StopRoundService::class);
        $category = $round->category_ids[0];
        $deadline = $this->t0->addSeconds(3 + 60);

        $rounds->saveAnswer($round->id, (string) $a->id, $category, "{$round->letter}ala", $deadline->addMilliseconds(700));
        $this->assertSame(1, StopAnswer::where(['round_id' => $round->id, 'user_id' => $a->id])->count());

        $this->expectException(StopException::class);
        $rounds->saveAnswer($round->id, (string) $a->id, $category, "{$round->letter}ola", $deadline->addMilliseconds(900));
    }

    #[Test]
    public function unknown_words_wait_for_review_or_are_accepted_by_policy_and_empty_text_deletes() : void
    {
        [, $round] = $this->startedGame();
        [$a] = $this->users;
        $rounds = app(StopRoundService::class);
        $open = $this->t0->addSeconds(3);
        [$c1, $c2] = $round->category_ids;

        $rounds->saveAnswer($round->id, (string) $a->id, $c1, "{$round->letter}desconocida", $open->addSeconds(2));
        $rounds->saveAnswer($round->id, (string) $a->id, $c2, "{$round->letter}algo", $open->addSeconds(2));
        $rounds->saveAnswer($round->id, (string) $a->id, $c2, '  ', $open->addSeconds(3)); // borra
        $rounds->saveAnswer($round->id, (string) $a->id, $c2, "{$round->letter}otra", $open->addSeconds(4)); // re-guardar tras borrar

        $rounds->closeRound($round->id, $open->addSeconds(61));

        $answers = StopAnswer::where('round_id', $round->id)->get()->keyBy('category_id');
        $this->assertSame(StopAnswerStatus::PENDING_REVIEW->value, $answers[$c1]->status);
        $this->assertSame(0, $answers[$c1]->points);
        $this->assertCount(2, $answers);
    }

    private function closeAndAssert(string $roundId, CarbonImmutable $now, User $a, User $b) : void
    {
        $summary = app(StopRoundService::class)->closeRound($roundId, $now);

        // A: "ala" (única, 100) + "ata" (compartida con B, 50) + bonus de STOP (25) = 175
        // B: "ola" (única, 100) + "ata" (compartida, 50) = 150
        $this->assertSame(175, $summary['totals'][(string) $a->id]);
        $this->assertSame(150, $summary['totals'][(string) $b->id]);
        $this->assertSame(25, $summary['stop_adjustment']);
        $this->assertSame(175, (int) StopPlayer::where('user_id', $a->id)->value('total_score'));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function makeRoom(int $roundsCount = 3, int $maxPlayers = 20) : void
    {
        $host = User::factory()->create();
        $this->room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala Stop', 'host_id' => $host->id,
            'max_players' => $maxPlayers, 'rounds_count' => $roundsCount, 'categories_per_round' => 2,
            'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
    }

    /** Aprueba palabras en el diccionario para las dos primeras categorías de la ronda. */
    private function seedWords($round, array $words) : void
    {
        foreach ($round->category_ids as $categoryId) {
            foreach ($words as $word) {
                StopWord::firstOrCreate(
                    ['category_id' => $categoryId, 'word' => \App\Domains\Games\Stop\Services\StopWordNormalizer::normalize($word)],
                    ['letter' => $round->letter, 'status' => 'approved'],
                );
            }
        }
    }

    /** @return array{0: \App\Domains\Games\Stop\Models\StopGame, 1: \App\Domains\Games\Stop\Models\StopRound} */
    private function startedGame(int $roundsCount = 3) : array
    {
        $this->makeRoom($roundsCount);
        $this->categories = [];
        foreach (['Nombre', 'Animal', 'Ciudad', 'Color'] as $name) {
            $this->categories[] = StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
        }

        $games = app(StopGameService::class);
        $game = $games->createGame($this->room);
        $this->users = [User::factory()->create(), User::factory()->create()];
        foreach ($this->users as $user) {
            $games->join($game, (string) $user->id);
        }

        return [$game, $games->start($game, $this->t0)];
    }

    private function stopError(StopRoundService $rounds, string $roundId, string $userId, \Carbon\CarbonInterface $at) : ?string
    {
        try {
            $rounds->pressStop($roundId, $userId, $at);
        } catch (StopException $e) {
            return $e->errorCode();
        }

        return null;
    }
}
