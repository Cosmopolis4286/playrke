<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopAnswerValidator;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Domains\Games\Stop\Services\StopWordNormalizer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Un plural cuyo singular está aprobado vale (y puntúa) como esa palabra; el resto sigue igual. */
class StopPluralFoldingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_plural_is_accepted_when_its_singular_is_approved_in_the_same_category() : void
    {
        $animal = $this->category('animal');
        $this->word($animal, 'gato');

        $result = app(StopAnswerValidator::class)->validate('G', (string) $animal->id, 'gatos', 'es');

        $this->assertSame(StopAnswerStatus::VALID, $result['status']);
        $this->assertSame('gato', $result['canonical']);
        $this->assertNull(app(StopAnswerValidator::class)->validate('G', (string) $animal->id, 'gato', 'es')['canonical'], 'la palabra exacta no es un plural');
    }

    #[Test]
    public function a_singular_and_its_plural_are_scored_as_the_same_shared_word() : void
    {
        config(['stop.countdown_seconds' => 3, 'stop.min_seconds_before_stop' => 0, 'stop.unknown_word_policy' => 'pending']);
        $t0 = CarbonImmutable::parse('2027-01-10 12:00:00');
        $host = User::factory()->create();
        $room = StopRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'Sala Stop', 'host_id' => $host->id, 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 2, 'round_seconds' => 60, 'grace_seconds' => 5]);
        foreach (['animal', 'fruit', 'color', 'object'] as $slug) {
            $this->category($slug);
        }
        $games = app(StopGameService::class);
        $game = $games->createGame($room);
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        foreach ([$a, $b] as $user) {
            $games->join($game, (string) $user->id);
        }
        $round = $games->start($game, $t0);
        $letter = mb_strtolower($round->letter);
        [$c1] = $round->category_ids;
        StopWord::firstOrCreate(['category_id' => $c1, 'word' => "{$letter}ato"], ['letter' => $round->letter, 'status' => 'approved']);

        $rounds = app(StopRoundService::class);
        $open = $t0->addSeconds(3);
        $rounds->saveAnswer($round->id, (string) $a->id, $c1, "{$letter}ato", $open->addSeconds(5));
        $rounds->saveAnswer($round->id, (string) $b->id, $c1, "{$letter}atos", $open->addSeconds(6));

        $summary = $rounds->closeRound($round->id, $open->addSeconds(70));

        $this->assertSame(50, $summary['totals'][(string) $a->id], 'compartida, no única');
        $this->assertSame(50, $summary['totals'][(string) $b->id]);
        $plural = StopAnswer::query()->where('round_id', $round->id)->where('user_id', $b->id)->first();
        $this->assertSame("{$letter}atos", $plural->normalized, 'se conserva lo que escribió');
        $this->assertSame(StopAnswerStatus::VALID->value, $plural->status);
    }

    #[Test]
    public function it_does_not_fold_when_it_should_not() : void
    {
        $validator = app(StopAnswerValidator::class);
        $animal = $this->category('animal');
        $country = $this->category('country');
        $this->word($animal, 'gato');
        $this->word($animal, 'gafas', 'rejected');         // el diccionario ya decidió sobre este plural
        $this->word($animal, 'gaviota', 'pending');         // un singular pendiente no cuenta
        $this->word($country, 'guatemala');

        $this->assertSame(StopAnswerStatus::INVALID, $validator->validate('G', (string) $animal->id, 'gafas', 'es')['status'], 'lo rechazado por el diccionario manda');
        $this->assertSame(StopAnswerStatus::PENDING_REVIEW, $validator->validate('G', (string) $animal->id, 'gaviotas', 'es')['status'], 'singular solo pendiente');
        $this->assertSame(StopAnswerStatus::PENDING_REVIEW, $validator->validate('G', (string) $country->id, 'guatemalas', 'es')['status'], 'los países no tienen plural');
        $this->assertSame(StopAnswerStatus::PENDING_REVIEW, $validator->validate('G', (string) $animal->id, 'gatas', 'es')['status'], 'otra palabra, no un plural');

        config(['stop.plural_folding.enabled' => false]);
        $this->assertSame(StopAnswerStatus::PENDING_REVIEW, $validator->validate('G', (string) $animal->id, 'gatos', 'es')['status'], 'se puede apagar');
    }

    #[Test]
    public function it_proposes_singular_candidates_only_for_single_words_of_four_letters_or_more() : void
    {
        $this->assertSame(['gato'], StopWordNormalizer::singularForms('gatos'));
        $this->assertEqualsCanonicalizing(['leon', 'leone'], StopWordNormalizer::singularForms('leones'));
        $this->assertContains('pez', StopWordNormalizer::singularForms('peces'));
        $this->assertContains('city', StopWordNormalizer::singularForms('cities', 'en'));
        $this->assertSame([], StopWordNormalizer::singularForms('gas'), 'palabra corta');
        $this->assertSame([], StopWordNormalizer::singularForms('mes'), 'palabra corta');
        $this->assertSame([], StopWordNormalizer::singularForms('oso hormiguero'), 'frase');
        $this->assertSame([], StopWordNormalizer::singularForms('gato'), 'no termina en s');
    }

    private function category(string $slug) : StopCategory
    {
        return StopCategory::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'name_es' => ucfirst($slug), 'is_active' => true]);
    }

    private function word(StopCategory $category, string $word, string $status = 'approved') : void
    {
        StopWord::create(['category_id' => $category->id, 'locale' => 'es', 'word' => $word, 'letter' => mb_strtoupper(mb_substr($word, 0, 1)), 'status' => $status]);
    }
}
