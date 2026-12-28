<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Sanitiza HTML editado por administradores (reglamento del Bingo, títulos de
 * la portada) con lista cerrada de etiquetas, igual que el cliente. La
 * sanitización del servidor es la defensa real: el cliente es la segunda capa.
 */
class HtmlSanitizer
{
    private const INLINE = 'br,span,strong,b,em,i,u,small';
    private const RICH = 'p,br,hr,span,div,strong,b,em,i,u,s,small,sub,sup,h1,h2,h3,h4,h5,h6,ul,ol,li,blockquote,a[href|title|target|rel],table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan]';

    private static ?HTMLPurifier $inline = null;

    private static ?HTMLPurifier $purifier = null;

    /** Solo formato en línea (títulos). */
    public static function inline(?string $html) : string
    {
        return (self::$inline ??= self::build(self::INLINE))->purify((string) $html);
    }

    /** Texto enriquecido (reglamento). */
    public static function rich(?string $html) : string
    {
        return (self::$purifier ??= self::build(self::RICH))->purify((string) $html);
    }

    private static function build(string $allowed) : HTMLPurifier
    {
        $config = HTMLPurifier_Config::createDefault();
        $cache = storage_path('framework/cache/htmlpurifier');
        if (! is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }

        $config->set('Cache.SerializerPath', is_writable($cache) ? $cache : null);
        $config->set('Cache.DefinitionImpl', is_writable($cache) ? 'Serializer' : null);
        $config->set('HTML.Allowed', $allowed);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        $config->set('HTML.TargetBlank', false);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('HTML.Nofollow', true);
        $config->set('Core.EscapeInvalidTags', false);

        return new HTMLPurifier($config);
    }
}
