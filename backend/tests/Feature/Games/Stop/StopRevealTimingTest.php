<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopRevealTiming;
use App\Domains\Games\Stop\Services\StopStatePresenter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** La revisión dura más con más jugadores (hasta un tope) y el cliente recibe cuándo acaba. */
class StopRevealTimingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_grows_with_the_players_above_four_up_to_the_cap() : void
    {
        config(['stop.reveal_seconds' => 8, 'stop.reveal_seconds_per_player' => 0.5, 'stop.reveal_seconds_max' => 20]);

        $this->assertSame(8, StopRevealTiming::seconds(2));
        $this->assertSame(8, StopRevealTiming::seconds(4));
        $this->assertSame(9, StopRevealTiming::seconds(5));
        $this->assertSame(16, StopRevealTiming::seconds(20));
        $this->assertSame(20, StopRevealTiming::seconds(100));
        $this->assertSame(20, StopRevealTiming::max());
    }

    #[Test]
    public function the_cap_never_goes_below_the_base_and_zero_per_player_keeps_it_fixed() : void
    {
        config(['stop.reveal_seconds' => 12, 'stop.reveal_seconds_per_player' => 0, 'stop.reveal_seconds_max' => 5]);

        $this->assertSame(12, StopRevealTiming::seconds(50));
        $this->assertSame(12, StopRevealTiming::max());
    }

    #[Test]
    public function the_review_tells_the_client_when_it_ends_and_whether_the_game_finishes_after_it() : void
    {
        config(['stop.enabled' => true, 'stop.reveal_seconds' => 8, 'stop.reveal_seconds_per_player' => 0.5, 'stop.reveal_seconds_max' => 20]);
        $category = StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)]);
        $users = User::factory()->count(10)->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $users[0]->id, 'locale' => 'en', 'visibility' => 'public',
            'status' => 'playing', 'max_players' => 20, 'rounds_count' => 2, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'playing', 'current_round' => 1]);
        foreach ($users as $user) {
            StopPlayer::create(['game_id' => $game->id, 'user_id' => $user->id]);
        }
        $closedAt = now()->subSecond()->startOfSecond();
        StopRound::create([
            'game_id' => $game->id, 'number' => 1, 'letter' => 'A', 'category_ids' => [(string) $category->id], 'status' => 'closed',
            'started_at' => now()->subMinute(), 'ends_at' => now()->subSeconds(2), 'closed_at' => $closedAt,
        ]);

        $reveal = app(StopStatePresenter::class)->snapshot($game->fresh(), (string) $users[1]->id, now())['reveal'];

        // 10 jugadores: 8 + ceil(0,5 × 6) = 11 s.
        $this->assertSame($closedAt->getTimestamp() * 1000 + 11_000, $reveal['next_round_at_ms']);
        $this->assertFalse($reveal['is_last_round']);

        $game->update(['current_round' => 2]);
        StopRound::create([
            'game_id' => $game->id, 'number' => 2, 'letter' => 'B', 'category_ids' => [(string) $category->id], 'status' => 'closed',
            'started_at' => now()->subMinute(), 'ends_at' => now()->subSeconds(2), 'closed_at' => $closedAt,
        ]);
        $last = app(StopStatePresenter::class)->snapshot($game->fresh(), (string) $users[1]->id, now())['reveal'];
        $this->assertTrue($last['is_last_round']);
    }
}
