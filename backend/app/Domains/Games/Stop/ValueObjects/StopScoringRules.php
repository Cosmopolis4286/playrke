<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\ValueObjects;

/** Puntos por categoría y del STOP. Valores de config('stop.scoring'), sobrescribibles por sala. */
final class StopScoringRules
{
    /** @param array<string, int>|null $overrides */
    public static function fromConfig(?array $overrides = null) : self
    {
        $values = array_merge((array) config('stop.scoring'), $overrides ?? []);

        return new self(
            solo: (int) ($values['solo'] ?? 150),
            unique: (int) ($values['unique'] ?? 100),
            shared: (int) ($values['shared'] ?? 50),
            stopBonus: (int) ($values['stop_bonus'] ?? 25),
            stopPenalty: (int) ($values['stop_penalty'] ?? 25),
        );
    }

    public function __construct(
        public readonly int $solo = 150,
        public readonly int $unique = 100,
        public readonly int $shared = 50,
        public readonly int $stopBonus = 25,
        public readonly int $stopPenalty = 25,
    ) {
    }
}
