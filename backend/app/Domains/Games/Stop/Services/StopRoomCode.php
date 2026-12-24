<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopRoom;
use RuntimeException;

/** Código de sala sin caracteres ambiguos (0/O, 1/I); reintenta si ya existe. */
final class StopRoomCode
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generate() : string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = '';
            for ($c = 0; $c < 8; $c++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if (! StopRoom::withTrashed()->where('code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException('No se pudo generar un código de sala único.');
    }
}
