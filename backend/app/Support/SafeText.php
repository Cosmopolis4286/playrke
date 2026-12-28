<?php

namespace App\Support;

/**
 * Normalización de texto libre escrito por usuarios.
 *
 * Quita caracteres de control (salvo salto de línea y tabulación) e
 * invisibles o de dirección de texto (U+202A–202E, U+2066–2069, U+200B/C,
 * U+2060, U+FEFF, U+00AD) usados para suplantar nombres, esconder texto o
 * invertir el orden visual. Conserva U+200D y los selectores de variación,
 * porque los emojis compuestos los necesitan.
 */
class SafeText
{
    private const CONTROL = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{80}-\x{9F}]/u';
    private const INVISIBLE = '/[\x{200B}\x{200C}\x{2060}\x{FEFF}\x{00AD}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}]/u';

    public static function clean(string $value) : string
    {
        if ($value === '') {
            return $value;
        }

        $out = preg_replace(self::INVISIBLE, '', $value);
        $out = $out === null ? $value : $out;
        $out = preg_replace(self::CONTROL, '', $out);

        return $out === null ? $value : $out;
    }

    /** Prefija con apóstrofo lo que una hoja de cálculo interpretaría como fórmula. */
    public static function csv(mixed $value) : mixed
    {
        // Los números (incluidos negativos y con +) no son fórmulas: se dejan tal cual.
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }

    /** @param  array<int|string, mixed>  $row */
    public static function csvRow(array $row) : array
    {
        return array_map([self::class, 'csv'], $row);
    }

    /** Escapa un valor que se inserta en una tabla o enlace Markdown de un correo. */
    public static function markdown(?string $value) : string
    {
        $value = self::clean((string) $value);

        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~])/', '\\\\$1', $value) ?? $value;
    }

    /**
     * fputcsv con neutralización de fórmulas. Todo export CSV debe escribir por aquí.
     *
     * @param resource                 $handle
     * @param array<int|string, mixed> $row
     */
    public static function putCsv($handle, array $row) : int|false
    {
        return fputcsv($handle, self::csvRow($row));
    }
}
