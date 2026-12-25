<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopStatePresenter;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** La parte común de la revisión se comparte unos segundos entre jugadores; lo propio (mi texto, mis votos) no. */
class StopRevealCacheTest extends TestCase
{
    use RefreshDatabase;

    private StopGame $game;

    private StopRound $round;

    /** @var list<User> */
    private array $users;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es'], 'stop.reveal_cache_seconds' => 60, 'stop.reports.hide_threshold' => 1]);
        Cache::flush();
        $this->withoutMiddleware(RoleMiddleware::class);
        Queue::fake();

        $category = StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)]);
        $this->users = User::factory()->count(3)->create()->all();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $this->users[0]->id, 'locale' => 'en', 'visibility' => 'public',
            'status' => 'playing', 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $this->game = StopGame::create(['room_id' => $room->id, 'status' => 'playing', 'current_round' => 1]);
        foreach ($this->users as $user) {
            StopPlayer::create(['game_id' => $this->game->id, 'user_id' => $user->id]);
        }
        $this->round = StopRound::create([
            'game_id' => $this->game->id, 'number' => 1, 'letter' => 'A', 'category_ids' => [(string) $category->id], 'status' => 'closed',
            'started_at' => now()->subMinute(), 'ends_at' => now(), 'closed_at' => now(),
        ]);
        // Una respuesta rara (estado "en revisión" y no parece una palabra): los demás la ven enmascarada, su autor no.
        StopAnswer::create(['round_id' => $this->round->id, 'user_id' => $this->users[0]->id, 'category_id' => $category->id, 'raw' => 'http://x.y', 'normalized' => 'http://x.y', 'status' => 'pending_review', 'points' => 0]);
        StopAnswer::create(['round_id' => $this->round->id, 'user_id' => $this->users[1]->id, 'category_id' => $category->id, 'raw' => 'Ant', 'normalized' => 'ant', 'status' => 'valid', 'points' => 10]);
    }

    #[Test]
    public function a_report_that_hides_an_answer_drops_the_cached_reveal() : void
    {
        $presenter = app(StopStatePresenter::class);
        $answer = StopAnswer::query()->where('user_id', $this->users[1]->id)->firstOrFail();
        $this->assertSame('Ant', array_column($presenter->snapshot($this->game, (string) $this->users[2]->id, now())['reveal']['answers'], 'text', 'user_id')[(string) $this->users[1]->id]);

        $this->actingAs($this->users[0])->postJson(route('stop.answers.report', $answer->id), ['reason' => 'offensive'])->assertOk()->assertJson(['hidden' => true]);

        $texts = array_column($presenter->snapshot($this->game, (string) $this->users[2]->id, now())['reveal']['answers'], 'text', 'user_id');
        $this->assertSame('•••', $texts[(string) $this->users[1]->id]);
    }

    #[Test]
    public function my_answers_come_from_the_shared_base_per_viewer() : void
    {
        $presenter = app(StopStatePresenter::class);
        $presenter->snapshot($this->game, (string) $this->users[0]->id, now());

        $mine = $presenter->snapshot($this->game, (string) $this->users[1]->id, now())['my_answers'];

        $this->assertSame(['Ant'], array_values((array) $mine));
    }

    #[Test]
    public function the_second_player_reuses_the_common_part_and_still_sees_only_their_own_text() : void
    {
        $presenter = app(StopStatePresenter::class);
        $first = $presenter->snapshot($this->game, (string) $this->users[0]->id, now());

        DB::enableQueryLog();
        $second = $presenter->snapshot($this->game, (string) $this->users[2]->id, now());
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $texts = fn (array $s) => array_column($s['reveal']['answers'], 'text', 'user_id');
        // Su autor ve su texto; los demás, enmascarado.
        $this->assertSame('http://x.y', $texts($first)[(string) $this->users[0]->id]);
        $this->assertSame('•••', $texts($second)[(string) $this->users[0]->id]);
        $this->assertSame('Ant', $texts($second)[(string) $this->users[1]->id]);
        $this->assertEquals((object) [], $second['my_answers']);

        // Sin la parte común (ya en caché) quedan las consultas del snapshot y las propias del jugador.
        $this->assertLessThanOrEqual(8, $queries, 'La segunda revisión debe reutilizar lo común.');
    }

    #[Test]
    public function with_the_cache_off_every_snapshot_is_built_fresh() : void
    {
        config(['stop.reveal_cache_seconds' => 0]);
        $presenter = app(StopStatePresenter::class);
        $presenter->snapshot($this->game, (string) $this->users[2]->id, now());

        StopAnswer::query()->where('user_id', $this->users[1]->id)->update(['raw' => 'Bee', 'normalized' => 'bee']);

        $texts = array_column($presenter->snapshot($this->game, (string) $this->users[2]->id, now())['reveal']['answers'], 'text', 'user_id');
        $this->assertSame('Bee', $texts[(string) $this->users[1]->id]);
    }
}
