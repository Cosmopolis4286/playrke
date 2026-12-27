<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopPlayerStat;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopBalanceReport;
use App\Domains\Games\Stop\Services\StopBots;
use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Domains\Games\Stop\Services\StopIntegrityService;
use App\Http\Middleware\RoleMiddleware;
use App\Jobs\Games\Stop\PlayStopBot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Modo práctica: un humano contra bots, sin tocar ranking, estadísticas, lobby ni informes. */
class StopPracticeTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp() : void
    {
        parent::setUp();
        Cache::flush();
        config(['stop.enabled' => true, 'stop.countdown_seconds' => 0, 'stop.min_seconds_before_stop' => 0, 'stop.default_locale' => 'es']);
        Queue::fake();
        Event::fake([\App\Events\Games\Stop\StopRoundStarted::class, \App\Events\Games\Stop\StopStopPressed::class, \App\Events\Games\Stop\StopRoundClosed::class, \App\Events\Games\Stop\StopGameFinished::class, \App\Events\Games\Stop\StopPlayersChanged::class]);
        $this->withoutMiddleware(RoleMiddleware::class);
        $this->me = User::factory()->create();
        foreach (['Nombre', 'Animal', 'Ciudad', 'Color', 'Fruta'] as $name) {
            $cat = StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
            foreach (['perro', 'pato', 'peru', 'pera'] as $w) {
                StopWord::create(['category_id' => $cat->id, 'letter' => 'P', 'word' => $w . substr($name, 0, 1), 'status' => 'approved', 'locale' => 'es']);
            }
        }
    }

    #[Test]
    public function a_bot_answers_with_dictionary_words_of_the_round_letter_and_a_hard_one_may_press_stop() : void
    {
        config(['stop.practice.levels.hard' => ['know' => 1.0, 'think' => [1, 2], 'stop' => 1.0]]);
        $gameId = $this->actingAs($this->me)->postJson(route('stop.practice'), ['bots' => 1, 'level' => 'hard', 'categories_per_round' => 3])->json('game_id');
        $round = StopRound::query()->where('game_id', $gameId)->firstOrFail();
        $round->update(['letter' => 'P']);
        $bot = User::query()->where('email', 'like', '%@' . StopBots::EMAIL_DOMAIN)->firstOrFail();

        (new PlayStopBot((string) $round->id, (string) $bot->id))->handle(app(\App\Domains\Games\Stop\Services\StopRoundService::class), app(StopGameRunner::class), app(StopBots::class));

        $answers = StopAnswer::query()->where(['round_id' => $round->id, 'user_id' => $bot->id])->get();
        $this->assertCount(3, $answers);
        $this->assertTrue($answers->every(fn ($a) => str_starts_with($a->normalized, 'p')));
        $this->assertSame('stopped', $round->refresh()->status);
        $this->assertSame((string) $bot->id, (string) $round->stopped_by_user_id);
    }

    #[Test]
    public function a_bot_that_knows_nothing_leaves_boxes_empty_and_never_stops_and_a_closed_round_is_ignored() : void
    {
        config(['stop.practice.levels.easy' => ['know' => 0.0, 'think' => [1, 2], 'stop' => 1.0]]);
        $gameId = $this->actingAs($this->me)->postJson(route('stop.practice'), ['bots' => 1, 'level' => 'easy'])->json('game_id');
        $round = StopRound::query()->where('game_id', $gameId)->firstOrFail();
        $bot = User::query()->where('email', 'like', '%@' . StopBots::EMAIL_DOMAIN)->firstOrFail();
        $run = fn () => (new PlayStopBot((string) $round->id, (string) $bot->id))->handle(app(\App\Domains\Games\Stop\Services\StopRoundService::class), app(StopGameRunner::class), app(StopBots::class));

        $run();
        $this->assertSame(0, StopAnswer::query()->count());
        $this->assertSame('open', $round->refresh()->status);

        $round->update(['status' => 'closed']);
        $run();
        $this->assertSame(0, StopAnswer::query()->count());
    }

    #[Test]
    public function asking_again_resumes_the_open_practice_game_and_the_options_are_validated() : void
    {
        $first = $this->actingAs($this->me)->postJson(route('stop.practice'))->assertCreated()->json('game_id');
        $again = $this->actingAs($this->me)->postJson(route('stop.practice'))->json('game_id');

        $this->assertSame($first, $again);
        $this->assertSame(1, StopGame::query()->count());
        $this->actingAs(User::factory()->create())->postJson(route('stop.practice'), ['bots' => 99])->assertUnprocessable();
        $this->actingAs(User::factory()->create())->postJson(route('stop.practice'), ['level' => 'dios'])->assertUnprocessable();
    }

    #[Test]
    public function leaving_a_practice_game_in_progress_cancels_it_and_it_can_be_switched_off() : void
    {
        $gameId = $this->actingAs($this->me)->postJson(route('stop.practice'))->json('game_id');

        $this->actingAs($this->me)->postJson(route('stop.games.leave', $gameId))->assertOk();
        $this->assertSame('cancelled', StopGame::query()->findOrFail($gameId)->status);

        config(['stop.practice.enabled' => false]);
        $this->actingAs($this->me)->postJson(route('stop.practice'))->assertNotFound();
    }

    #[Test]
    public function practice_never_counts_for_stats_signals_reports_or_rematch() : void
    {
        $gameId = $this->actingAs($this->me)->postJson(route('stop.practice'), ['bots' => 2, 'rounds_count' => 1])->json('game_id');
        $game = StopGame::query()->findOrFail($gameId);
        $game->update(['status' => 'finished', 'finished_at' => now()]);
        \App\Domains\Games\Stop\Models\StopRoom::query()->whereKey($game->room_id)->update(['status' => 'finished']);

        app(\App\Domains\Games\Stop\Services\StopPlayerStatsService::class)->recordFinishedGame($gameId);
        app(StopIntegrityService::class)->analyze($gameId);

        $this->assertSame(0, StopPlayerStat::query()->count());
        $this->assertSame(0, \App\Domains\Games\Stop\Models\StopIntegritySignal::query()->count());
        $this->assertSame(0, app(StopBalanceReport::class)->generate()['games']);
        $this->actingAs($this->me)->postJson(route('stop.games.rematch', $gameId))->assertStatus(409);
        $this->actingAs($this->me)->getJson(route('stop.games.show', $gameId))->assertOk()->assertJsonPath('room.practice', true);
    }

    #[Test]
    public function starting_practice_creates_a_private_playing_game_with_inactive_bots_and_schedules_them() : void
    {
        $res = $this->actingAs($this->me)->postJson(route('stop.practice'), ['bots' => 3, 'level' => 'hard'])->assertCreated();

        $game = StopGame::query()->findOrFail($res->json('game_id'));
        $this->assertSame('playing', $game->status);
        $this->assertSame(4, StopPlayer::query()->where('game_id', $game->id)->count());
        $room = \App\Domains\Games\Stop\Models\StopRoom::query()->findOrFail($game->room_id);
        $this->assertTrue($room->is_practice);
        $this->assertSame('private', $room->visibility);
        $this->assertSame('hard', $room->bot_level);

        $bots = User::query()->where('email', 'like', '%@' . StopBots::EMAIL_DOMAIN)->get();
        $this->assertCount(3, $bots);
        $this->assertTrue($bots->every(fn (User $b) => $b->status === 'INACTIVE'));

        $round = StopRound::query()->where('game_id', $game->id)->firstOrFail();
        Queue::assertPushed(PlayStopBot::class, 3);
        Queue::assertNotPushed(PlayStopBot::class, fn (PlayStopBot $j) => $j->botUserId === (string) $this->me->id);

        // Ni en el lobby ni mirable.
        $this->assertSame([], $this->actingAs(User::factory()->create())->getJson(route('stop.lobby'))->json('live'));
        $this->actingAs(User::factory()->create())->getJson(route('stop.games.show', $game->id))->assertNotFound();
        $this->assertSame((string) $round->game_id, (string) $game->id);
    }
}
