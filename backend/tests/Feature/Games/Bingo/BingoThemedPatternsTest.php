<?php

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Services\Game\BingoPatternPositionResolver;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use Carbon\CarbonImmutable;
use Database\Seeders\BingoPatternSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Patrones temáticos de sistema y "patrón del día". */
class BingoThemedPatternsTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function el_seeder_crea_los_patrones_tematicos_de_forma_idempotente() : void
    {
        (new BingoPatternSeeder)->run();
        (new BingoPatternSeeder)->run();

        foreach (range(18, 24) as $numId) {
            $this->assertSame(1, BingoPattern::where('num_id', $numId)->whereNull('user_id')->count(), "num_id {$numId}");
        }
    }

    #[Test]
    public function cada_patron_tematico_resuelve_las_casillas_esperadas_sin_la_libre() : void
    {
        (new BingoPatternSeeder)->run();
        $resolver = new BingoPatternPositionResolver;

        // num_id → casillas a marcar (la libre N3 no cuenta, queda free=true o fuera).
        $expected = [18 => 4, 19 => 16, 20 => 8, 21 => 8, 22 => 9, 23 => 8, 24 => 8];

        foreach ($expected as $numId => $count) {
            $pattern = BingoPattern::where('num_id', $numId)->whereNull('user_id')->firstOrFail();
            $cells = collect($resolver->resolve($pattern, BingoVariant::BINGO_75))->reject(fn ($c) => $c['free']);

            $this->assertCount($count, $cells, $pattern->name);
            $this->assertCount($count, $cells->unique(fn ($c) => $c['col'] . $c['row']), $pattern->name . ' sin duplicados');
        }
    }

    #[Test]
    public function el_patron_del_dia_es_determinista_rota_y_se_marca_en_la_lista() : void
    {
        $day = CarbonImmutable::parse('2026-12-19 10:00:00');

        $this->assertSame(BingoPattern::ofTheDayNumId($day), BingoPattern::ofTheDayNumId($day->setTime(23, 59)));
        $this->assertContains(BingoPattern::ofTheDayNumId($day), BingoPattern::FEATURED_POOL);
        $this->assertNotSame(BingoPattern::ofTheDayNumId($day), BingoPattern::ofTheDayNumId($day->addDay()));

        (new BingoPatternSeeder)->run();
        $labelled = BingoPattern::labelPatternOfTheDay(
            BingoPattern::whereNull('user_id')->get(['id', 'name', 'num_id', 'user_id']),
        );

        $marked = $labelled->filter(fn ($p) => str_contains($p->name, 'patrón del día'));
        $this->assertCount(1, $marked);
        $this->assertSame(BingoPattern::ofTheDayNumId(), (int) $marked->first()->num_id);
    }
}
