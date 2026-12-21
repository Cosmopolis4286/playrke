<?php

namespace Tests\Unit\Domains\Trivia\Services;

use App\Domains\Games\Trivia\Enums\TriviaBattleAbility as A;
use App\Domains\Games\Trivia\Services\TriviaBattleEffectResolver as R;
use PHPUnit\Framework\TestCase;

/**
 * Matriz de interacciones del resolutor de Trivia Battle. Las habilidades se
 * lanzan en la pregunta 3 y sus efectos rigen desde la 4.
 */
class TriviaBattleEffectResolverTest extends TestCase
{
    private const Q = 3;

    public function test_a_clean_attack_lands_and_grants_the_target_immunity_for_the_following_question() : void
    {
        $r = R::resolve(self::Q, $this->players(), [$this->act(1, 'a', A::TIME_DRAIN, 'b')]);

        $this->assertSame(R::OUTCOME_APPLIED, $r['outcomes'][1]);
        $this->assertSame(['time_drain', 'immunity'], $this->types($r, 'b'));
        $this->assertSame([], $r['effects']['a']);
        $this->assertSame(4, $this->effectOf($r, 'b', 'time_drain')['until']);
        $this->assertSame(A::TIME_DRAIN_MS, $this->effectOf($r, 'b', 'time_drain')['value']);
        $this->assertSame(5, $this->effectOf($r, 'b', 'immunity')['from']);
    }

    public function test_a_redundant_attack_does_not_consume_the_shield() : void
    {
        $players = $this->players(['b' => [$this->fx('shield', 4, 5, 'b')], 'c' => []]);

        $r = R::resolve(self::Q, $players, [
            $this->act(1, 'a', A::TIME_DRAIN, 'b'),
            $this->act(2, 'c', A::SABOTAGE, 'b'),
        ]);

        $this->assertSame(R::OUTCOME_BLOCKED_BY_SHIELD, $r['outcomes'][1]);
        $this->assertSame(R::OUTCOME_REDUNDANT, $r['outcomes'][2]);
    }

    public function test_a_shield_blocks_one_attack_and_is_consumed() : void
    {
        $players = $this->players(['b' => [$this->fx('shield', 4, 5, 'b')]]);

        $r = R::resolve(self::Q, $players, [$this->act(1, 'a', A::SABOTAGE, 'b')]);

        $this->assertSame(R::OUTCOME_BLOCKED_BY_SHIELD, $r['outcomes'][1]);
        $this->assertSame([], $r['effects']['b']);
    }

    public function test_a_shield_cast_in_the_same_round_protects_against_an_earlier_attack() : void
    {
        // El ataque llegó antes (sequence 1) que el escudo (sequence 2): las
        // fases mandan, el escudo se resuelve antes que los ataques.
        $r = R::resolve(self::Q, $this->players(), [
            $this->act(1, 'a', A::TIME_DRAIN, 'b'),
            $this->act(2, 'b', A::SHIELD),
        ]);

        $this->assertSame(R::OUTCOME_BLOCKED_BY_SHIELD, $r['outcomes'][1]);
        $this->assertSame(R::OUTCOME_APPLIED, $r['outcomes'][2]);
        $this->assertSame([], $r['effects']['b']);
    }

    public function test_costs_and_cooldowns_are_defined_for_every_ability() : void
    {
        foreach (A::cases() as $ability) {
            $this->assertGreaterThan(0, $ability->cost());
            $this->assertGreaterThan(0, $ability->cooldownQuestions());
        }

        $this->assertEqualsCanonicalizing([A::TIME_DRAIN, A::SABOTAGE], array_values(array_filter(A::cases(), fn (A $a) => $a->requiresTarget())));
        $this->assertNull(A::PURGE->effectType());
    }

    public function test_expired_effects_are_dropped_and_a_shield_lasts_two_questions() : void
    {
        $players = $this->players(['a' => [$this->fx('time_drain', 3, 3, 'b', 4000), $this->fx('shield', 2, 4, 'a')]]);

        $r = R::resolve(self::Q, $players, []);

        $this->assertSame(['shield'], $this->types($r, 'a'));

        $r = R::resolve(self::Q, $this->players(), [$this->act(1, 'a', A::SHIELD)]);
        $this->assertSame([4, 5], [$r['effects']['a'][0]['from'], $r['effects']['a'][0]['until']]);
    }

    public function test_immunity_blocks_further_attacks() : void
    {
        $players = $this->players(['b' => [$this->fx('immunity', 4, 4, 'a')]]);

        $r = R::resolve(self::Q, $players, [$this->act(1, 'a', A::TIME_DRAIN, 'b')]);

        $this->assertSame(R::OUTCOME_BLOCKED_BY_IMMUNITY, $r['outcomes'][1]);
        $this->assertSame(['immunity'], $this->types($r, 'b'));
    }

    public function test_input_is_not_mutated_and_the_resolution_is_repeatable() : void
    {
        $players = $this->players(['b' => [$this->fx('shield', 4, 5, 'b')]]);
        $snapshot = $players;
        $actions = [$this->act(1, 'a', A::TIME_DRAIN, 'b')];

        $first = R::resolve(self::Q, $players, $actions);

        $this->assertSame($snapshot, $players);
        $this->assertEquals($first, R::resolve(self::Q, $players, $actions));
    }

    public function test_invalid_targets_are_rejected_without_side_effects() : void
    {
        $r = R::resolve(self::Q, $this->players(), [
            $this->act(1, 'a', A::TIME_DRAIN, 'a'),
            $this->act(2, 'a', A::SABOTAGE, 'ghost'),
            $this->act(3, 'a', A::TIME_DRAIN, null),
            $this->act(4, 'ghost', A::SHIELD),
        ]);

        $this->assertSame(R::OUTCOME_INVALID_TARGET, $r['outcomes'][1]);
        $this->assertSame(R::OUTCOME_INVALID_TARGET, $r['outcomes'][2]);
        $this->assertSame(R::OUTCOME_INVALID_TARGET, $r['outcomes'][3]);
        $this->assertSame(R::OUTCOME_INVALID_TARGET, $r['outcomes'][4]);
        $this->assertSame([], $r['effects']['a']);
        $this->assertSame([], $r['effects']['b']);
        $this->assertArrayNotHasKey('ghost', $r['effects']);
    }

    public function test_only_the_first_attack_by_sequence_lands_on_a_player() : void
    {
        $r = R::resolve(self::Q, $this->players(['c' => []]), [
            $this->act(2, 'c', A::SABOTAGE, 'b'),
            $this->act(1, 'a', A::TIME_DRAIN, 'b'),
        ]);

        $this->assertSame(R::OUTCOME_APPLIED, $r['outcomes'][1]);
        $this->assertSame(R::OUTCOME_REDUNDANT, $r['outcomes'][2]);
        $this->assertSame(['time_drain', 'immunity'], $this->types($r, 'b'));
    }

    public function test_purge_removes_existing_negatives_but_not_those_landing_in_the_same_round() : void
    {
        $players = $this->players(['b' => [$this->fx('sabotage', 4, 4, 'a', 30)]]);

        $r = R::resolve(self::Q, $players, [
            $this->act(1, 'a', A::TIME_DRAIN, 'b'),
            $this->act(2, 'b', A::PURGE),
        ]);

        $this->assertSame(R::OUTCOME_CLEANSED, $r['outcomes'][2]);
        $this->assertSame(R::OUTCOME_APPLIED, $r['outcomes'][1]);
        $this->assertSame(['time_drain', 'immunity'], $this->types($r, 'b'));
    }

    public function test_purge_with_nothing_to_remove_reports_it() : void
    {
        $r = R::resolve(self::Q, $this->players(), [$this->act(1, 'a', A::PURGE)]);

        $this->assertSame(R::OUTCOME_NOTHING_TO_CLEANSE, $r['outcomes'][1]);
    }

    public function test_self_buffs_apply_to_the_next_question_and_do_not_stack() : void
    {
        $r = R::resolve(self::Q, $this->players(), [
            $this->act(1, 'a', A::BET),
            $this->act(2, 'a', A::BET),
            $this->act(3, 'b', A::HINT),
        ]);

        $this->assertSame(R::OUTCOME_APPLIED, $r['outcomes'][1]);
        $this->assertSame(R::OUTCOME_REDUNDANT, $r['outcomes'][2]);
        $this->assertSame(['double_points'], $this->types($r, 'a'));
        $this->assertSame(['hint'], $this->types($r, 'b'));
        $this->assertSame(4, $r['effects']['a'][0]['from']);
    }

    public function test_the_result_does_not_depend_on_the_order_the_actions_are_received() : void
    {
        $players = $this->players(['c' => [$this->fx('sabotage', 4, 4, 'a', 30)], 'd' => []]);
        $actions = [
            $this->act(1, 'a', A::TIME_DRAIN, 'b'),
            $this->act(2, 'd', A::SABOTAGE, 'b'),
            $this->act(3, 'b', A::SHIELD),
            $this->act(4, 'c', A::PURGE),
            $this->act(5, 'd', A::BET),
        ];
        $expected = R::resolve(self::Q, $players, $actions);

        for ($i = 0; $i < 25; $i++) {
            $shuffled = $actions;
            shuffle($shuffled);
            $this->assertEquals($expected, R::resolve(self::Q, $players, $shuffled));
        }
    }

    private function act(int $sequence, string $actor, A $ability, ?string $target = null) : array
    {
        return ['sequence' => $sequence, 'actor' => $actor, 'ability' => $ability, 'target' => $target];
    }

    private function effectOf(array $result, string $player, string $type) : array
    {
        foreach ($result['effects'][$player] as $effect) {
            if ($effect['type'] === $type) {
                return $effect;
            }
        }

        $this->fail("No hay efecto {$type} en {$player}.");
    }

    private function fx(string $type, int $from, int $until, string $source, int $value = 0) : array
    {
        return ['type' => $type, 'from' => $from, 'until' => $until, 'source' => $source, 'value' => $value];
    }

    private function players(array $overrides = []) : array
    {
        return array_merge(['a' => [], 'b' => []], $overrides);
    }

    private function types(array $result, string $player) : array
    {
        return array_map(fn (array $e) => $e['type'], $result['effects'][$player]);
    }
}
