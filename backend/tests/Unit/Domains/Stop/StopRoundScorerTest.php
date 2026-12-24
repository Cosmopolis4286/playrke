<?php

namespace Tests\Unit\Domains\Stop;

use App\Domains\Games\Stop\Services\StopRoundScorer;
use App\Domains\Games\Stop\Services\StopWordNormalizer;
use App\Domains\Games\Stop\ValueObjects\StopScoringRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StopRoundScorerTest extends TestCase
{
    public static function normalizations() : array
    {
        return [
            'tildes y mayúsculas' => ['  Árbol  ', 'arbol'],
            'espacios dobles' => ['San   José', 'san jose'],
            'signos' => ['¡Perro!', 'perro'],
            'conserva la ñ' => ['Ñandú', 'ñandu'],
            'diéresis' => ['Pingüino', 'pinguino'],
            'vacía' => ['   ', ''],
        ];
    }

    #[Test]
    public function a_pending_review_word_scores_zero_but_does_not_penalize_the_stopper() : void
    {
        $pending = (new StopRoundScorer)->score([
            ['user_id' => 'a', 'category_id' => 'c1', 'normalized' => 'mesa', 'valid' => true],
            ['user_id' => 'a', 'category_id' => 'c2', 'normalized' => 'zorzal', 'valid' => false, 'pending' => true],
        ], ['c1', 'c2'], ['a', 'b'], new StopScoringRules, 'a');

        // Sin bonus (no todo es válido) y sin penalización (la palabra puede ser real y solo falta en el diccionario).
        $this->assertSame(0, $pending['stop_adjustment']);
        $this->assertSame(150, $pending['totals']['a']);

        // Una respuesta inválida junto a una pendiente sí penaliza.
        $both = (new StopRoundScorer)->score([
            ['user_id' => 'a', 'category_id' => 'c1', 'normalized' => 'zorzal', 'valid' => false, 'pending' => true],
            ['user_id' => 'a', 'category_id' => 'c2', 'normalized' => 'xx', 'valid' => false],
        ], ['c1', 'c2'], ['a'], new StopScoringRules, 'a');
        $this->assertSame(-25, $both['stop_adjustment']);
    }

    #[Test]
    public function it_extracts_the_first_letter_keeping_the_n_tilde() : void
    {
        $this->assertSame('Ñ', StopWordNormalizer::firstLetter('ñandu'));
        $this->assertSame('', StopWordNormalizer::firstLetter(''));
    }

    #[Test]
    #[DataProvider('normalizations')]
    public function it_normalizes_words(string $raw, string $expected) : void
    {
        $this->assertSame($expected, StopWordNormalizer::normalize($raw));
    }

    #[Test]
    public function it_scores_solo_unique_and_shared_answers() : void
    {
        $answers = [
            // Categoría c1: a y b escriben lo mismo (compartida), c otra palabra (única).
            ['user_id' => 'a', 'category_id' => 'c1', 'normalized' => 'mesa', 'valid' => true],
            ['user_id' => 'b', 'category_id' => 'c1', 'normalized' => 'mesa', 'valid' => true],
            ['user_id' => 'c', 'category_id' => 'c1', 'normalized' => 'moto', 'valid' => true],
            // Categoría c2: solo a tiene respuesta válida; b escribió algo inválido.
            ['user_id' => 'a', 'category_id' => 'c2', 'normalized' => 'madrid', 'valid' => true],
            ['user_id' => 'b', 'category_id' => 'c2', 'normalized' => 'xx', 'valid' => false],
        ];

        $result = (new StopRoundScorer)->score($answers, ['c1', 'c2'], ['a', 'b', 'c'], new StopScoringRules, null);

        $this->assertSame([50, 50, 100, 150, 0], $result['answers']);
        $this->assertSame(['a' => 200, 'b' => 50, 'c' => 100], $result['totals']);
        $this->assertSame(0, $result['stop_adjustment']);
    }

    #[Test]
    public function players_without_answers_get_zero_and_rules_are_configurable() : void
    {
        $result = (new StopRoundScorer)->score([
            ['user_id' => 'a', 'category_id' => 'c1', 'normalized' => 'mesa', 'valid' => true],
        ], ['c1'], ['a', 'b'], new StopScoringRules(solo: 10, unique: 5, shared: 2, stopBonus: 1, stopPenalty: 1), null);

        $this->assertSame(['a' => 10, 'b' => 0], $result['totals']);
    }

    #[Test]
    public function the_stopper_gets_a_bonus_only_with_every_answer_valid() : void
    {
        $answers = [
            ['user_id' => 'a', 'category_id' => 'c1', 'normalized' => 'mesa', 'valid' => true],
            ['user_id' => 'a', 'category_id' => 'c2', 'normalized' => 'madrid', 'valid' => true],
        ];
        $result = (new StopRoundScorer)->score($answers, ['c1', 'c2'], ['a', 'b'], new StopScoringRules, 'a');

        $this->assertSame(25, $result['stop_adjustment']);
        $this->assertSame(150 + 150 + 25, $result['totals']['a']);
    }

    #[Test]
    public function the_stopper_is_penalized_with_an_invalid_or_missing_answer() : void
    {
        $withInvalid = (new StopRoundScorer)->score([
            ['user_id' => 'a', 'category_id' => 'c1', 'normalized' => 'mesa', 'valid' => true],
            ['user_id' => 'a', 'category_id' => 'c2', 'normalized' => 'zzz', 'valid' => false],
        ], ['c1', 'c2'], ['a', 'b'], new StopScoringRules, 'a');

        $this->assertSame(-25, $withInvalid['stop_adjustment']);
        $this->assertSame(150 - 25, $withInvalid['totals']['a']);

        // Una categoría sin fila (respuesta borrada) también cuenta como incompleta.
        $missing = (new StopRoundScorer)->score([
            ['user_id' => 'a', 'category_id' => 'c1', 'normalized' => 'mesa', 'valid' => true],
        ], ['c1', 'c2'], ['a'], new StopScoringRules, 'a');
        $this->assertSame(-25, $missing['stop_adjustment']);
    }
}
