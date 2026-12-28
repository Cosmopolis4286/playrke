<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Nombre de usuario público: 3–30 caracteres ASCII (letras, números, punto,
 * guion y guion bajo), empezando por letra o número. Sin espacios, HTML,
 * invisibles ni letras de otros alfabetos que imiten a las latinas.
 */
class SafeUsername implements ValidationRule
{
    public const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{2,29}$/';

    public function validate(string $attribute, mixed $value, Closure $fail) : void
    {
        if (! is_string($value) || ! preg_match(self::PATTERN, $value)) {
            $fail('El nombre de usuario debe tener entre 3 y 30 caracteres: letras, números, punto, guion o guion bajo.');
        }
    }
}
