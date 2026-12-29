<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopAnswerValidator;
use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Events\Games\Stop\StopGameFinished;
use App\Events\Games\Stop\StopRoundClosed;
use App\Events\Games\Stop\StopRoundStarted;
use App\Events\Games\Stop\StopStopPressed;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Palabras desconocidas: se registran, los jugadores las votan y el diccionario aprende. */
class StopWordVotingTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\MakesStopStaff;

    private User $author;
    private string $categoryId;
    private User $voterA;
    private User $voterB;
    private string $wordId;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.unknown_word_policy' => 'pending', 'stop.moderation.votes_to_decide' => 2, 'stop.moderation.min_account_age_hours' => 0]);
        Queue::fake();
        Event::fake([StopRoundStarted::class, StopStopPressed::class, StopRoundClosed::class, StopGameFinished::class]);
        $this->withoutMiddleware(RoleMiddleware::class);

        foreach (['Uno', 'Dos', 'Tres'] as $name) {
            StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
        }
        [$this->author, $this->voterA, $this->voterB] = [$this->stopStaff(), User::factory()->create(), User::factory()->create()];
        $this->playRoundWithUnknownWord();
    }

    #[Test]
    public function a_contested_word_is_not_decided_and_a_voter_can_change_the_vote() : void
    {
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertOk();
        $this->actingAs($this->voterB)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'reject'])
            ->assertOk()->assertJson(['status' => 'pending', 'approvals' => 1, 'rejections' => 1]);

        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'reject'])
            ->assertOk()->assertJson(['status' => 'rejected', 'approvals' => 0, 'rejections' => 2]);
    }

    #[Test]
    public function a_small_room_needs_only_its_possible_voters_but_never_fewer_than_two_votes() : void
    {
        config(['stop.moderation.votes_to_decide' => 5]);

        // 3 jugadores, 1 autor → 2 votantes posibles: con 2 votos basta.
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertOk()->assertJson(['status' => 'pending']);
        $this->actingAs($this->voterB)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertOk()->assertJson(['status' => 'approved']);
    }

    #[Test]
    public function an_admin_can_decide_a_pending_word_from_the_queue() : void
    {
        $this->actingAs($this->voterA)->get(route('stop.admin.words'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Games/Stop/Admin/Words')->has('words', 3));

        $this->actingAs($this->voterA)->putJson(route('stop.admin.words.moderate', $this->wordId), ['status' => 'rejected'])
            ->assertOk()->assertJson(['status' => 'rejected']);
        $this->assertSame('rejected', StopWord::findOrFail($this->wordId)->status);
    }

    #[Test]
    public function an_unknown_word_is_registered_as_pending_and_offered_for_voting() : void
    {
        $word = StopWord::findOrFail($this->wordId);
        $this->assertSame('pending', $word->status);

        $state = $this->actingAs($this->voterA)->getJson(route('stop.games.show', StopRound::first()->game_id))->json();
        $offered = collect($state['reveal']['answers'])->firstWhere('word_id', $this->wordId);
        $this->assertNotNull($offered);
        $this->assertSame(0, $offered['points']);
    }

    #[Test]
    public function brand_new_accounts_cannot_vote() : void
    {
        config(['stop.moderation.min_account_age_hours' => 24]);

        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertForbidden();

        $this->voterA->forceFill(['created_at' => now()->subDays(2)])->save();
        $this->actingAs($this->voterA->fresh())->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertOk();
    }

    #[Test]
    public function enough_votes_decide_the_word_and_the_dictionary_learns_it() : void
    {
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])
            ->assertOk()->assertJson(['status' => 'pending', 'approvals' => 1]);
        $this->actingAs($this->voterB)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])
            ->assertOk()->assertJson(['status' => 'approved']);

        $round = StopRound::first();
        $word = StopWord::findOrFail($this->wordId);
        $result = app(StopAnswerValidator::class)->validate($round->letter, (string) $word->category_id, $word->word, $word->locale);
        $this->assertSame('valid', $result['status']->value);

        // Decidida: ya no se vota.
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'reject'])->assertStatus(409);
    }

    #[Test]
    public function someone_who_wrote_the_word_in_any_game_cannot_vote_it() : void
    {
        $word = StopWord::findOrFail($this->wordId);
        $round = StopRound::firstOrFail();
        // voterB también la escribió (en otra ronda cerrada): ya no puede votarla.
        \App\Domains\Games\Stop\Models\StopAnswer::create([
            'round_id' => $round->id, 'user_id' => $this->voterB->id, 'category_id' => $word->category_id,
            'raw' => $word->word, 'normalized' => $word->word, 'status' => 'pending_review', 'points' => 0,
        ]);

        $this->actingAs($this->voterB)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertForbidden();
    }

    #[Test]
    public function the_author_and_outsiders_cannot_vote_and_votes_are_validated() : void
    {
        $this->actingAs($this->author)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertForbidden();
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'maybe'])->assertStatus(422);
        $this->assertSame(0, StopWord::findOrFail($this->wordId)->approvals_count);
    }

    #[Test]
    public function the_daily_vote_cap_applies_but_changing_a_vote_is_free() : void
    {
        config(['stop.moderation.max_votes_per_day' => 1]);
        $other = StopWord::query()->where('id', '!=', $this->wordId)->where('status', 'pending')->firstOrFail();

        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertOk();
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $other->id), ['vote' => 'approve'])->assertStatus(429);
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'reject'])->assertOk();
    }

    #[Test]
    public function the_state_only_carries_my_votes_for_the_words_of_the_current_review() : void
    {
        $gameId = StopRound::firstOrFail()->game_id;
        $this->actingAs($this->voterA)->postJson(route('stop.words.vote', $this->wordId), ['vote' => 'approve'])->assertOk();
        // Un voto antiguo sobre otra palabra que ya no está en la revisión no debe viajar en el estado.
        $old = StopWord::create(['category_id' => StopCategory::first()->id, 'locale' => 'en', 'letter' => 'Z', 'word' => 'zzold', 'status' => 'pending']);
        \App\Domains\Games\Stop\Models\StopWordVote::create(['word_id' => $old->id, 'user_id' => $this->voterA->id, 'vote' => 'reject']);

        $votes = $this->actingAs($this->voterA)->getJson(route('stop.games.show', $gameId))->json('my_votes');

        $this->assertSame([$this->wordId => 'approve'], $votes);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function playRoundWithUnknownWord() : void
    {
        $created = $this->actingAs($this->author)->postJson(route('stop.games.store'), [
            'title' => 'Votación', 'rounds_count' => 1, 'categories_per_round' => 3, 'round_seconds' => 30,
        ])->json();
        foreach ([$this->author, $this->voterA, $this->voterB] as $user) {
            $this->actingAs($user)->postJson(route('stop.games.join'), ['code' => $created['code']])->assertOk();
        }
        $this->actingAs($this->author)->postJson(route('stop.games.start', $created['game_id']))->assertOk();

        $round = StopRound::firstOrFail();
        $this->travelTo($round->started_at->addSeconds(5));
        $unknown = $round->letter . 'qzxv';
        foreach ($round->category_ids as $i => $categoryId) {
            $this->categoryId = (string) $categoryId;
            $this->actingAs($this->author)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => (string) $categoryId, 'text' => $unknown])->assertOk();
            $this->actingAs($this->voterA)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => (string) $categoryId, 'text' => $round->letter . 'abc' . $i])->assertOk();
        }
        $this->travelTo($round->ends_at->addSeconds(2));
        app(StopGameRunner::class)->closeRound((string) $round->id);

        // Las palabras válidas de relleno no interesan; quedan las tres desconocidas (una por categoría).
        StopWord::query()->where('word', 'like', '%abc%')->delete();
        $this->wordId = (string) StopWord::query()->where('word', mb_strtolower($unknown))->where('category_id', $round->category_ids[0])->value('id');
    }
}
