<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopRewardsService;
use App\Models\GameParticipation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** XP, misiones y logros al terminar una partida de Stop, con las reglas contra el abuso. */
class StopRewardsTest extends TestCase
{
    use RefreshDatabase;

    private StopCategory $category;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.rewards.enabled' => true, 'stop.rewards.min_players' => 2, 'stop.rewards.min_rounds_answered' => 2, 'stop.rewards.max_games_per_day' => 5]);
        $this->category = StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)]);
    }

    #[Test]
    public function a_game_with_an_invalid_answer_is_not_perfect_and_there_is_no_my_rewards_without_a_reward() : void
    {
        (new \Database\Seeders\StopAchievementSeeder)->run();
        [$a, $b] = User::factory()->count(2)->create();
        $game = $this->game([[$a, 1, [1, 2, 3]], [$b, 2, [1, 2, 3]]], rounds: 3);
        \App\Domains\Games\Stop\Models\StopAnswer::query()->where('user_id', $b->id)->limit(1)->update(['status' => 'invalid']);
        config(['stop.rewards.enabled' => false]);

        app(StopRewardsService::class)->award((string) $game->id);

        $this->assertSame(0, \App\Models\UserAchievement::count());
        config(['stop.enabled' => true]);
        $this->assertNull($this->actingAs($a)->getJson(route('stop.games.show', $game->id))->assertOk()->json('my_rewards'));
    }

    #[Test]
    public function a_player_must_answer_in_at_least_half_of_the_rounds() : void
    {
        [$a, $b] = User::factory()->count(2)->create();
        $game = $this->game([[$a, 1, [1, 2, 3, 4]], [$b, 2, [1, 2]]], rounds: 4); // b: 2 de 4 rondas = justo la mitad
        $other = $this->game([[$a, 1, [1, 2, 3, 4]], [$b, 2, [1]]], rounds: 4); // b: 1 de 4

        app(StopRewardsService::class)->award((string) $game->id);
        app(StopRewardsService::class)->award((string) $other->id);

        $this->assertTrue(GameParticipation::where(['game' => 'stop', 'room_id' => $game->id, 'user_id' => $b->id])->exists());
        $this->assertFalse(GameParticipation::where(['game' => 'stop', 'room_id' => $other->id, 'user_id' => $b->id])->exists());
        $this->assertTrue(GameParticipation::where(['game' => 'stop', 'room_id' => $other->id, 'user_id' => $a->id])->exists());
    }

    #[Test]
    public function finishing_a_real_game_awards_xp_through_the_normal_flow() : void
    {
        config(['stop.enabled' => true, 'stop.min_seconds_before_stop' => 0, 'stop.countdown_seconds' => 3, 'stop.rewards.min_rounds_answered' => 1]);
        $t0 = \Carbon\CarbonImmutable::parse('2027-01-10 12:00:00');
        [$winner, $loser] = User::factory()->count(2)->create();
        $room = StopRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'S', 'host_id' => $winner->id, 'max_players' => 10, 'rounds_count' => 1, 'categories_per_round' => 1, 'round_seconds' => 60, 'grace_seconds' => 5]);
        StopCategory::create(['name' => 'Otra', 'slug' => 'otra-' . Str::random(4)]);
        $games = app(\App\Domains\Games\Stop\Services\StopGameService::class);
        $game = $games->createGame($room);
        $games->join($game, (string) $winner->id);
        $games->join($game, (string) $loser->id);
        $round = $games->start($game, $t0);
        $rounds = app(\App\Domains\Games\Stop\Services\StopRoundService::class);
        $open = $t0->addSeconds(3);
        $category = (string) $round->category_ids[0];
        $rounds->saveAnswer($round->id, (string) $winner->id, $category, "{$round->letter}ala", $open->addSeconds(5));
        $rounds->saveAnswer($round->id, (string) $loser->id, $category, 'zzzz', $open->addSeconds(6));
        $rounds->pressStop($round->id, (string) $winner->id, $open->addSeconds(10));
        $rounds->closeRound($round->id, $open->addSeconds(20));
        $this->assertNull($games->advance($game->fresh(), $open->addSeconds(30)));

        $this->assertSame(2, GameParticipation::where(['game' => 'stop', 'room_id' => $game->id])->count());
        $this->assertTrue((bool) GameParticipation::where(['game' => 'stop', 'user_id' => $winner->id])->value('won'));
    }

    #[Test]
    public function it_is_idempotent_per_game() : void
    {
        [$a, $b] = User::factory()->count(2)->create();
        $game = $this->game([[$a, 1, [1, 2]], [$b, 2, [1, 2]]], rounds: 2);

        app(StopRewardsService::class)->award((string) $game->id);
        app(StopRewardsService::class)->award((string) $game->id);

        $this->assertSame(2, GameParticipation::where('game', 'stop')->count());
    }

    #[Test]
    public function nothing_is_awarded_for_practice_a_lone_finisher_a_player_who_left_or_one_who_only_watched() : void
    {
        [$a, $b, $c] = User::factory()->count(3)->create();

        // Práctica contra bots.
        $practice = $this->game([[$a, 1, [1, 2]], [$b, 2, [1, 2]]], rounds: 2, practice: true);
        // Un solo jugador llega al final (el otro abandonó).
        $lone = $this->game([[$a, 1, [1, 2]], [$b, 2, [1, 2], true]], rounds: 2);
        // Dos llegan al final, pero uno no escribió nada: solo recibe quien participó.
        $watch = $this->game([[$a, 1, [1, 2]], [$b, 2, [1, 2]], [$c, 3, []]], rounds: 2);

        foreach ([$practice, $lone, $watch] as $g) {
            app(StopRewardsService::class)->award((string) $g->id);
        }

        $this->assertSame(0, GameParticipation::where(['game' => 'stop', 'room_id' => $practice->id])->count());
        $this->assertSame(0, GameParticipation::where(['game' => 'stop', 'room_id' => $lone->id])->count());
        $this->assertEqualsCanonicalizing([(string) $a->id, (string) $b->id], GameParticipation::where(['game' => 'stop', 'room_id' => $watch->id])->pluck('user_id')->map(fn ($i) => (string) $i)->all());
    }

    #[Test]
    public function players_who_finished_and_took_part_get_play_xp_and_the_winner_the_win_xp() : void
    {
        [$a, $b] = User::factory()->count(2)->create();
        $game = $this->game([[$a, 1, [1, 2, 3]], [$b, 2, [1, 2, 3]]], rounds: 3);

        app(StopRewardsService::class)->award((string) $game->id);

        $wins = GameParticipation::where(['game' => 'stop', 'room_id' => $game->id])->get()->keyBy('user_id');
        $this->assertCount(2, $wins);
        $this->assertTrue($wins[$a->id]->won);
        $this->assertFalse($wins[$b->id]->won);
        $this->assertGreaterThan($wins[$b->id]->xp_awarded, $wins[$a->id]->xp_awarded, 'ganar da más XP que jugar');
        $this->assertGreaterThan(0, $wins[$b->id]->xp_awarded);
    }

    #[Test]
    public function stop_achievements_unlock_for_wins_and_perfect_games_and_the_final_screen_shows_the_rewards() : void
    {
        (new \Database\Seeders\StopAchievementSeeder)->run();
        (new \Database\Seeders\StopAchievementSeeder)->run(); // idempotente
        $this->assertSame(5, \App\Models\Achievement::where('code', 'like', 'stop\\_%')->count());

        [$a, $b] = User::factory()->count(2)->create();
        $game = $this->game([[$a, 1, [1, 2, 3]], [$b, 2, [1, 2, 3]]], rounds: 3);
        \App\Domains\Games\Stop\Models\StopPlayerStat::create(['user_id' => $a->id, 'games_played' => 1, 'games_won' => 1]); // lo que dejan las estadísticas al terminar

        app(StopRewardsService::class)->award((string) $game->id);

        $codes = fn (User $u) => \App\Models\UserAchievement::where('user_id', $u->id)->with('achievement')->get()->pluck('achievement.code')->sort()->values()->all();
        $this->assertSame(['stop_champion', 'stop_perfect_game'], $codes($a));
        $this->assertSame(['stop_perfect_game'], $codes($b), 'perder también puede ser una partida perfecta');

        config(['stop.enabled' => true]);
        $mine = $this->actingAs($a)->getJson(route('stop.games.show', $game->id))->assertOk()->json('my_rewards');
        $this->assertTrue($mine['won']);
        $this->assertGreaterThan(0, $mine['xp']);
        $this->assertEqualsCanonicalizing(['Campeón de Stop', 'Partida perfecta'], $mine['achievements']);
    }

    #[Test]
    public function the_switch_turns_it_off_and_a_failure_never_throws() : void
    {
        [$a, $b] = User::factory()->count(2)->create();
        $game = $this->game([[$a, 1, [1, 2]], [$b, 2, [1, 2]]], rounds: 2);

        config(['stop.rewards.enabled' => false]);
        app(StopRewardsService::class)->award((string) $game->id);
        $this->assertSame(0, GameParticipation::where('game', 'stop')->count());

        config(['stop.rewards.enabled' => true]);
        app(StopRewardsService::class)->award('no-existe');
        $this->assertSame(0, GameParticipation::where('game', 'stop')->count());
    }

    #[Test]
    public function there_is_a_daily_cap_of_rewarded_games_per_player() : void
    {
        config(['stop.rewards.max_games_per_day' => 2]);
        [$a, $b] = User::factory()->count(2)->create();

        foreach (range(1, 4) as $i) {
            $game = $this->game([[$a, 1, [1, 2]], [$b, 2, [1, 2]]], rounds: 2);
            app(StopRewardsService::class)->award((string) $game->id);
        }

        $this->assertSame(2, GameParticipation::where(['game' => 'stop', 'user_id' => $a->id])->count());
    }

    /**
     * Partida terminada. Cada jugador: [usuario, posición, rondas en las que escribió, abandonó?].
     *
     * @param list<array{0: User, 1: int, 2: list<int>, 3?: bool}> $entries
     */
    private function game(array $entries, int $rounds, bool $practice = false) : StopGame
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'S', 'host_id' => $entries[0][0]->id, 'max_players' => 10, 'rounds_count' => $rounds,
            'categories_per_round' => 1, 'round_seconds' => 60, 'grace_seconds' => 5, 'status' => 'finished', 'is_practice' => $practice,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'finished', 'current_round' => $rounds, 'finished_at' => now()]);
        $roundIds = [];
        foreach (range(1, $rounds) as $n) {
            $roundIds[$n] = StopRound::create([
                'game_id' => $game->id, 'number' => $n, 'letter' => 'A', 'category_ids' => [(string) $this->category->id], 'status' => 'closed',
                'started_at' => now()->subMinutes(5), 'ends_at' => now()->subMinutes(4), 'closed_at' => now()->subMinutes(3),
            ])->id;
        }
        foreach ($entries as $entry) {
            [$user, $position, $answeredRounds] = $entry;
            $left = $entry[3] ?? false;
            StopPlayer::create(['game_id' => $game->id, 'user_id' => $user->id, 'total_score' => 10 - $position, 'position' => $position, 'left_at' => $left ? now() : null]);
            foreach ($answeredRounds as $n) {
                StopAnswer::create(['round_id' => $roundIds[$n], 'user_id' => $user->id, 'category_id' => $this->category->id, 'raw' => 'Ala', 'normalized' => 'ala', 'status' => 'valid', 'points' => 10]);
            }
        }

        return $game;
    }
}
