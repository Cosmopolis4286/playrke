<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Cifra al guardar y descifra al leer, pero tolera valores antiguos en texto plano (filas anteriores al cifrado que aún
 * no se migraron): si no se pueden descifrar se devuelven tal cual en vez de lanzar excepción.
 */
final class TolerantEncrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes) : ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return (string) $value;
        }
    }

    public function set(Model $model, string $key, mixed $value, array $attributes) : ?string
    {
        return $value === null || $value === '' ? $value : Crypt::encryptString((string) $value);
    }
}
