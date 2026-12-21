<?php

namespace Tests\Unit\Domains\Trivia\Services;

use App\Domains\Games\Trivia\Services\TriviaAnswerScorer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Paridad con la fórmula que vivía inline en TriviaAnswerController::store():
 * round(1000 + 500 * max(0, 1 - tiempo / plazo)), ×2 con doble puntaje, 0 si falla.
 */
class TriviaAnswerScorerTest extends TestCase
{
    public static function cases() : array
    {
        $out = [];
        foreach ([true, false] as $correct) {
            foreach ([false, true] as $double) {
                foreach ([[0, 20000], [300, 20000], [9999, 20000], [10000, 15000], [20000, 20000], [25000, 20000], [5000, 25000], [1, 1], [0, 0]] as [$rt, $limit]) {
                    $out['correct=' . (int) $correct . ' double=' . (int) $double . " rt={$rt} limit={$limit}"] = [$correct, $rt, $limit, $double];
                }
            }
        }

        return $out;
    }

    public function test_a_penalty_discounts_a_percentage_of_the_final_points() : void
    {
        $full = TriviaAnswerScorer::score(true, 0, 20000)['points'];

        $this->assertSame(1500, $full);
        $this->assertSame(1050, TriviaAnswerScorer::score(true, 0, 20000, false, 30)['points']);
        $this->assertSame(2100, TriviaAnswerScorer::score(true, 0, 20000, true, 30)['points']);
        $this->assertSame(0, TriviaAnswerScorer::score(false, 0, 20000, false, 30)['points']);
        $this->assertSame(0, TriviaAnswerScorer::score(true, 0, 20000, false, 100)['points']);
        $this->assertSame($full, TriviaAnswerScorer::score(true, 0, 20000, false, -5)['points']);
    }

    public function test_breakdown_adds_up_to_the_points() : void
    {
        $r = TriviaAnswerScorer::score(true, 5000, 20000, true);

        $this->assertSame(($r['base'] + $r['speed_bonus']) * $r['multiplier'], $r['points']);
        $this->assertSame(2, $r['multiplier']);
        $this->assertSame(1375 * 2, $r['points']);
    }

    #[DataProvider('cases')]
    public function test_matches_the_original_formula(bool $correct, int $rt, int $limit, bool $double) : void
    {
        $result = TriviaAnswerScorer::score($correct, $rt, $limit, $double);

        $this->assertSame($this->legacy($correct, $rt, $limit, $double), $result['points']);
    }

    public function test_wrong_or_late_answers_score_zero_even_with_double_points() : void
    {
        $this->assertSame(0, TriviaAnswerScorer::score(false, 100, 20000, true)['points']);
    }

    /** Implementación de referencia: copia literal de la fórmula original. */
    private function legacy(bool $correct, int $rt, int $limit, bool $double) : int
    {
        $points = 0;
        if ($correct) {
            $factor = max(0.0, 1.0 - ($rt / max(1, $limit)));
            $points = (int) round(1000 + 500 * $factor);
            if ($double) {
                $points *= 2;
            }
        }

        return $points;
    }
}
