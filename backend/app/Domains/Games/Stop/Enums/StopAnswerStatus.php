<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Enums;

enum StopAnswerStatus : string
{
    case INVALID = 'invalid';
    case PENDING = 'pending';
    /** Cumple la letra pero no está en el diccionario: espera revisión; puntúa 0. */
    case PENDING_REVIEW = 'pending_review';
    case VALID = 'valid';
}
