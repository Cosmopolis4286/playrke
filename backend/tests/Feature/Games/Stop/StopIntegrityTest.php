<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopIntegritySignal;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopIntegrityService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Señales anti-trampa: indicios para revisión humana; nunca tocan puntos ni respuestas. */
class StopIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private array $cats = [];

    private StopGame $game;

    /** @var list<User> */
    private array $users;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true]);
        foreach (['A', 'B', 'C'] as $n) {
            $this->cats[] = (string) StopCategory::create(['name' => $n, 'slug' => Str::slug($n) . '-' . Str::random(4)])->id;
        }
        $this->users = User::factory()->count(4)->create()->all();
        $room = StopRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'S', 'host_id' => $this->users[0]->id, 'visibility' => 'public', 'max_players' => 10, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5]);
        $this->game = StopGame::create(['room_id' => $room->id, 'status' => 'finished', 'current_round' => 3]);
    }

    #[Test]
    public function a_pair_repeating_words_nobody_else_wrote_is_flagged_only_with_three_or_more_players() : void
    {
        $start = now()->subMinutes(10)->startOfSecond();
        for ($n = 1; $n <= 3; $n++) {
            $round = $this->round($n, $start->copy()->addMinutes($n));
            $this->fill($round, $this->users[0], 30, ["rara{$n}a", "rara{$n}b", 'perro']);
            $this->fill($round, $this->users[1], 30, ["rara{$n}a", "rara{$n}b", 'perro']);   // perro lo escriben 3: no cuenta
            $this->fill($round, $this->users[2], 30, ["otra{$n}", "distinta{$n}", 'perro']);
        }

        $signals = array_values(array_filter(app(StopIntegrityService::class)->detect((string) $this->game->id), fn ($s) => $s['type'] === StopIntegrityService::SHARED));

        $this->assertCount(1, $signals);
        $this->assertSame(6, $signals[0]['count']);
        $this->assertEqualsCanonicalizing([(string) $this->users[0]->id, (string) $this->users[1]->id], [$signals[0]['user_id'], $signals[0]['other_user_id']]);

        // Con dos jugadores todo coincide por definición: sin señal.
        StopAnswer::query()->where('user_id', $this->users[2]->id)->delete();
        $this->assertSame([], app(StopIntegrityService::class)->detect((string) $this->game->id));
    }

    #[Test]
    public function analyze_stores_signals_is_idempotent_and_never_touches_answers_or_points() : void
    {
        $start = now()->subMinutes(10)->startOfSecond();
        foreach ([1, 2] as $n) {
            $this->fill($this->round($n, $start->copy()->addMinutes($n)), $this->users[0], 1, ['a', 'b', 'c']);
        }
        $before = StopAnswer::query()->count();

        app(StopIntegrityService::class)->analyze((string) $this->game->id);
        app(StopIntegrityService::class)->analyze((string) $this->game->id);

        $this->assertSame(1, StopIntegritySignal::query()->count());
        $this->assertSame($before, StopAnswer::query()->count());
    }

    #[Test]
    public function filling_every_box_within_seconds_in_several_rounds_is_flagged_but_one_round_is_not() : void
    {
        $start = now()->subMinutes(10)->startOfSecond();
        foreach ([1, 2] as $n) {
            $round = $this->round($n, $start->copy()->addMinutes($n));
            $this->fill($round, $this->users[0], 1, ['uno', 'dos', 'tres']);   // 1 s: imposible
            $this->fill($round, $this->users[1], 20, ['uno', 'dos', 'tres']);  // humano
        }
        $once = $this->round(3, $start->copy()->addMinutes(9));
        $this->fill($once, $this->users[1], 1, ['x', 'y', 'z']);              // una sola ronda rápida no basta

        $signals = app(StopIntegrityService::class)->detect((string) $this->game->id);

        $this->assertCount(1, $signals);
        $this->assertSame(StopIntegrityService::INSTANT, $signals[0]['type']);
        $this->assertSame((string) $this->users[0]->id, $signals[0]['user_id']);
        $this->assertSame(2, $signals[0]['count']);
    }

    #[Test]
    public function it_can_be_switched_off_and_the_command_lists_repeat_offenders() : void
    {
        $start = now()->subMinutes(10)->startOfSecond();
        foreach ([1, 2] as $n) {
            $this->fill($this->round($n, $start->copy()->addMinutes($n)), $this->users[0], 1, ['a', 'b', 'c']);
        }
        config(['stop.integrity.enabled' => false]);
        app(StopIntegrityService::class)->analyze((string) $this->game->id);
        $this->assertSame(0, StopIntegritySignal::query()->count());

        config(['stop.integrity.enabled' => true]);
        app(StopIntegrityService::class)->analyze((string) $this->game->id);
        $this->artisan('stop:signals', ['--min' => 2])->expectsOutputToContain('Sin jugadores con señales repetidas')->assertSuccessful();
        $this->artisan('stop:signals', ['--min' => 1])->assertSuccessful();
    }

    /** @param list<string> $words */
    private function fill(StopRound $round, User $user, int $seconds, array $words) : void
    {
        foreach ($this->cats as $i => $categoryId) {
            $answer = StopAnswer::create([
                'round_id' => $round->id, 'user_id' => $user->id, 'category_id' => $categoryId, 'raw' => $words[$i], 'normalized' => $words[$i], 'status' => 'valid', 'points' => 10,
            ]);
            $answer->forceFill(['created_at' => $round->started_at->copy()->addSeconds($seconds)])->saveQuietly();
        }
    }

    private function round(int $number, $startedAt) : StopRound
    {
        return StopRound::create([
            'game_id' => $this->game->id, 'number' => $number, 'letter' => chr(64 + $number), 'category_ids' => $this->cats,
            'status' => 'closed', 'started_at' => $startedAt, 'ends_at' => $startedAt->copy()->addSeconds(60),
        ]);
    }
}
