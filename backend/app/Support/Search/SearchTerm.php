<?php

namespace App\Support\Search;

use App\Support\SafeText;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Texto de búsqueda de los listados: se limpia, se acota, se escapan %, _ y \ (el usuario escribe texto, no un patrón)
 * y las búsquedas de administración van por PREFIJO de palabra sobre columnas con índice.
 */
final class SearchTerm
{
    /** Devuelve el término limpio (sin invisibles, 2–100 caracteres) o null si no hay nada que buscar. Ignora arreglos. */
    public static function clean(mixed $value, ?int $min = null, ?int $max = null) : ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $term = trim(preg_replace('/\s+/u', ' ', SafeText::clean((string) $value)) ?? '');
        $term = mb_substr($term, 0, $max ?? (int) config('search.max_length', 100));

        return mb_strlen($term) >= ($min ?? (int) config('search.min_length', 2)) ? $term : null;
    }

    /** Escapa los comodines de LIKE. */
    public static function escape(string $term) : string
    {
        return addcslashes($term, '\\%_');
    }

    /** Patrón «empieza por». */
    public static function prefix(string $term) : string
    {
        return self::escape($term) . '%';
    }

    /** Patrón «contiene» (escapado; no usa índices). */
    public static function contains(string $term) : string
    {
        return '%' . self::escape($term) . '%';
    }

    /**
     * Cada palabra del término debe empezar alguna de las columnas (prefijo → usa los índices). Así «juan perez» encuentra
     * a Juan (nombre) Perez (apellido) y «mail1@» encuentra por correo. Con search.contains=true los nombres
     * vuelven a ser «contiene».
     *
     * @param  list<string>  $prefixColumns  username, email, phone… (siempre prefijo)
     * @param  list<string>  $nameColumns    first_name, last_name (prefijo, o contiene si está activado)
     */
    public static function wherePrefixWords(EloquentBuilder|QueryBuilder $query, string $term, array $prefixColumns, array $nameColumns = []) : void
    {
        $containsNames = (bool) config('search.contains', false);

        foreach (array_slice(explode(' ', $term), 0, 5) as $word) {
            $query->where(function($q) use ($word, $prefixColumns, $nameColumns, $containsNames) {
                foreach ($prefixColumns as $column) {
                    $q->orWhere($column, 'like', self::prefix($word));
                }
                foreach ($nameColumns as $column) {
                    $q->orWhere($column, 'like', $containsNames ? self::contains($word) : self::prefix($word));
                }
            });
        }
    }
}
