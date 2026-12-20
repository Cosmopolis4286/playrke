<?php

namespace App\Services\Roles\Player\External;

/**
 * Forma única de guardar y comparar el teléfono de un jugador externo.
 *
 * Antes cada sitio lo trataba distinto: ExternalPlayer guardaba el texto
 * tal cual lo tecleó el vendedor, UserPurchaseCode lo truncaba a 14
 * caracteres (la columna admite 20) y el registro comparaba solo dígitos.
 * Un mismo número escrito "+58 412-123 4567" y "+584121234567" terminaba
 * en filas distintas, y los teléfonos largos quedaban cortados.
 *
 * Canónica: sin espacios ni signos salvo un "+" inicial, máximo 20
 * caracteres (el ancho de la columna).
 */
final class ExternalPlayerPhone
{
    public const MAX_LENGTH = 20;

    /**
     * Valores con los que puede estar guardado el mismo número: el canónico
     * y el texto crudo (filas anteriores a la normalización).
     *
     * @return list<string>
     */
    public static function lookupVariants(?string $phone) : array
    {
        return array_values(array_unique(array_filter([
            self::normalize($phone),
            trim((string) $phone),
        ], static fn (string $value) : bool => $value !== '')));
    }

    public static function normalize(?string $phone) : string
    {
        $phone = trim((string) $phone);
        $plus = str_starts_with($phone, '+') ? '+' : '';
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        return substr($plus . $digits, 0, self::MAX_LENGTH);
    }
}
