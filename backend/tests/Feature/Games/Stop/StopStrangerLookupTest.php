<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Quien no participa no puede distinguir una partida existente (p. ej. una sala privada) de un id inventado. */
class StopStrangerLookupTest extends TestCase
{
    use RefreshDatabase;

    private StopAnswer $answer;

    private StopGame $game;

    private User $guest;

    private User $host;

    private StopRound $round;

    private User $stranger;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        $this->withoutMiddleware(RoleMiddleware::class);
        Queue::fake();

        [$this->host, $this->guest, $this->stranger] = User::factory()->count(3)->create()->all();
        $category = StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)]);
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Privada', 'host_id' => $this->host->id, 'locale' => 'en', 'visibility' => 'private',
            'status' => 'playing', 'max_players' => 10, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $this->game = StopGame::create(['room_id' => $room->id, 'status' => 'playing', 'current_round' => 1]);
        foreach ([$this->host, $this->guest] as $user) {
            StopPlayer::create(['game_id' => $this->game->id, 'user_id' => $user->id]);
        }
        $this->round = StopRound::create([
            'game_id' => $this->game->id, 'number' => 1, 'letter' => 'A', 'category_ids' => [(string) $category->id], 'status' => 'closed',
            'started_at' => now()->subMinute(), 'ends_at' => now(),
        ]);
        $this->answer = StopAnswer::create(['round_id' => $this->round->id, 'user_id' => $this->host->id, 'category_id' => $category->id, 'raw' => 'Ant', 'normalized' => 'ant', 'status' => 'valid', 'points' => 10]);
    }

    #[Test]
    public function a_player_who_is_not_the_host_still_gets_a_forbidden() : void
    {
        $this->actingAs($this->guest)->postJson(route('stop.games.start', $this->game->id))->assertForbidden();
        $this->actingAs($this->guest)->postJson(route('stop.games.cancel', $this->game->id))->assertForbidden();
        $this->actingAs($this->guest)->postJson(route('stop.invitations.store', $this->game->id), ['username' => 'nadie'])->assertForbidden();
    }

    #[Test]
    public function a_stranger_gets_the_same_answer_for_a_real_private_game_and_an_invented_id() : void
    {
        $fake = '1111111111111111111';
        $calls = [
            ['getJson', fn ($id) => route('stop.games.show', $id), []],
            ['postJson', fn ($id) => route('stop.games.start', $id), []],
            ['postJson', fn ($id) => route('stop.games.cancel', $id), []],
            ['postJson', fn ($id) => route('stop.games.rematch', $id), []],
            ['postJson', fn ($id) => route('stop.invitations.store', $id), ['username' => 'nadie']],
        ];

        foreach ($calls as [$method, $url, $body]) {
            $real = $this->actingAs($this->stranger)->{$method}($url((string) $this->game->id), $body);
            $invented = $this->actingAs($this->stranger)->{$method}($url($fake), $body);

            $this->assertSame($invented->getStatusCode(), $real->getStatusCode(), $url((string) $this->game->id));
            $this->assertSame(404, $real->getStatusCode());
        }

        $this->actingAs($this->stranger)->putJson(route('stop.rounds.answer', $this->round->id), ['category_id' => '1', 'text' => 'x'])->assertNotFound();
        $this->actingAs($this->stranger)->postJson(route('stop.rounds.stop', $this->round->id))->assertNotFound();
        $this->actingAs($this->stranger)->postJson(route('stop.answers.report', $this->answer->id), ['reason' => 'spam'])->assertNotFound();
    }
}
