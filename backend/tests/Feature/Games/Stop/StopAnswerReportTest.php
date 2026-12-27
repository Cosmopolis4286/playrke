<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopAnswerReport;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopBalanceReport;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Reportar respuestas: solo en la revisión, de otros, una vez; varios reportes la ocultan a los demás. */
class StopAnswerReportTest extends TestCase
{
    use RefreshDatabase;

    private StopAnswer $answer;

    private User $author;

    private StopGame $game;

    private User $outsider;

    /** @var list<User> */
    private array $players;

    private StopRound $round;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es'], 'stop.reports.hide_threshold' => 3, 'stop.reports.max_per_game' => 10]);
        $this->withoutMiddleware(RoleMiddleware::class);
        Queue::fake();

        $category = StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)]);
        [$this->author, $this->outsider] = User::factory()->count(2)->create()->all();
        $this->players = User::factory()->count(4)->create()->all();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $this->author->id, 'locale' => 'en', 'visibility' => 'public',
            'status' => 'playing', 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $this->game = StopGame::create(['room_id' => $room->id, 'status' => 'playing', 'current_round' => 1]);
        foreach ([$this->author, ...$this->players] as $user) {
            StopPlayer::create(['game_id' => $this->game->id, 'user_id' => $user->id]);
        }
        $this->round = StopRound::create([
            'game_id' => $this->game->id, 'number' => 1, 'letter' => 'A', 'category_ids' => [(string) $category->id], 'status' => 'closed',
            'started_at' => now()->subMinute(), 'ends_at' => now(),
        ]);
        $this->answer = StopAnswer::create([
            'round_id' => $this->round->id, 'user_id' => $this->author->id, 'category_id' => $category->id, 'raw' => 'Ass', 'normalized' => 'ass', 'status' => 'valid', 'points' => 10,
        ]);
    }

    #[Test]
    public function a_player_reports_once_and_the_report_is_idempotent() : void
    {
        $url = route('stop.answers.report', $this->answer->id);

        $this->actingAs($this->players[0])->postJson($url, ['reason' => 'offensive'])->assertOk()->assertJson(['success' => true, 'hidden' => false]);
        $this->actingAs($this->players[0])->postJson($url, ['reason' => 'spam'])->assertOk();

        $this->assertSame(1, StopAnswerReport::count());
        $this->assertSame('offensive', StopAnswerReport::firstOrFail()->reason);
    }

    #[Test]
    public function an_answer_of_a_round_still_open_cannot_be_reported() : void
    {
        $this->round->update(['status' => 'open']);

        $this->actingAs($this->players[0])->postJson(route('stop.answers.report', $this->answer->id), ['reason' => 'offensive'])
            ->assertStatus(422)->assertJson(['error_code' => 'STOP_CANNOT_REPORT']);
    }

    #[Test]
    public function each_player_has_a_cap_of_reports_per_game() : void
    {
        config(['stop.reports.max_per_game' => 1]);
        $second = StopAnswer::create([
            'round_id' => $this->round->id, 'user_id' => $this->players[1]->id, 'category_id' => StopCategory::firstOrFail()->id,
            'raw' => 'Cat', 'normalized' => 'cat', 'status' => 'valid', 'points' => 10,
        ]);

        $this->actingAs($this->players[0])->postJson(route('stop.answers.report', $this->answer->id), ['reason' => 'spam'])->assertOk();
        $this->actingAs($this->players[0])->postJson(route('stop.answers.report', $second->id), ['reason' => 'spam'])
            ->assertStatus(429)->assertJson(['error_code' => 'STOP_TOO_MANY_REPORTS']);
        $this->actingAs($this->players[0])->postJson(route('stop.answers.report', $this->answer->id), ['reason' => 'spam'])->assertOk(); // repetir no cuenta
    }

    #[Test]
    public function enough_reports_hide_the_text_from_everyone_but_its_author_and_other_reasons_do_not_count() : void
    {
        $url = route('stop.answers.report', $this->answer->id);
        $this->actingAs($this->players[0])->postJson($url, ['reason' => 'offensive'])->assertJson(['hidden' => false]);
        $this->actingAs($this->players[1])->postJson($url, ['reason' => 'spam'])->assertJson(['hidden' => false]);
        $this->actingAs($this->players[2])->postJson($url, ['reason' => 'other'])->assertJson(['hidden' => false]);

        $this->assertSame('Ass', $this->revealedText($this->players[3]));

        $this->actingAs($this->players[3])->postJson($url, ['reason' => 'offensive'])->assertJson(['hidden' => true]);

        $this->assertSame('•••', $this->revealedText($this->players[2]));
        $this->assertSame('Ass', $this->revealedText($this->author), 'su autor sigue viendo lo que escribió');
    }

    #[Test]
    public function only_players_of_the_game_can_report_and_never_their_own_answer_or_an_unknown_reason() : void
    {
        $url = route('stop.answers.report', $this->answer->id);

        $this->actingAs($this->outsider)->postJson($url, ['reason' => 'offensive'])->assertStatus(404)->assertJson(['error_code' => 'STOP_NOT_IN_GAME']);
        $this->actingAs($this->author)->postJson($url, ['reason' => 'offensive'])->assertStatus(422)->assertJson(['error_code' => 'STOP_CANNOT_REPORT']);
        $this->actingAs($this->players[0])->postJson($url, ['reason' => 'because'])->assertStatus(422);
        $this->actingAs($this->players[0])->postJson($url)->assertStatus(422);

        $this->assertSame(0, StopAnswerReport::count());
    }

    #[Test]
    public function the_balance_report_counts_reports_hidden_answers_and_the_most_reported_words_without_identities() : void
    {
        $this->game->update(['status' => 'finished', 'finished_at' => now()]);
        foreach ([0, 1, 2] as $i) {
            $this->actingAs($this->players[$i])->postJson(route('stop.answers.report', $this->answer->id), ['reason' => $i === 2 ? 'other' : 'offensive'])->assertOk();
        }
        $this->actingAs($this->players[3])->postJson(route('stop.answers.report', $this->answer->id), ['reason' => 'spam'])->assertOk();

        $reports = app(StopBalanceReport::class)->generate()['reports'];

        $this->assertSame(4, $reports['total']);
        $this->assertEqualsCanonicalizing(['offensive' => 2, 'other' => 1, 'spam' => 1], $reports['by_reason']);
        $this->assertSame(1, $reports['hidden_answers']);
        $this->assertSame([['word' => 'ass', 'times' => 4]], $reports['top_words']);
        $this->assertStringNotContainsString((string) $this->players[0]->id, json_encode($reports));
    }

    #[Test]
    public function the_reveal_carries_the_reason_of_each_answer_so_the_client_can_explain_it() : void
    {
        $this->answer->update(['status' => 'invalid', 'reason' => 'wrong_letter']);
        Cache::flush();

        $res = $this->actingAs($this->players[1])->getJson(route('stop.games.show', $this->game->id))->assertOk();

        $this->assertSame('wrong_letter', $res->json('reveal.answers.0.reason'));
    }

    #[Test]
    public function the_snapshot_tells_which_answers_i_already_reported_and_carries_the_answer_id() : void
    {
        $this->actingAs($this->players[0])->postJson(route('stop.answers.report', $this->answer->id), ['reason' => 'spam'])->assertOk();

        $mine = $this->actingAs($this->players[0])->getJson(route('stop.games.show', $this->game->id))->assertOk();
        $other = $this->actingAs($this->players[1])->getJson(route('stop.games.show', $this->game->id))->assertOk();

        $this->assertSame([(string) $this->answer->id], $mine->json('my_reports'));
        $this->assertSame([], $other->json('my_reports'));
        $this->assertSame((string) $this->answer->id, $mine->json('reveal.answers.0.id'));
    }

    private function revealedText(User $viewer) : string
    {
        return (string) $this->actingAs($viewer)->getJson(route('stop.games.show', $this->game->id))->assertOk()->json('reveal.answers.0.text');
    }
}
