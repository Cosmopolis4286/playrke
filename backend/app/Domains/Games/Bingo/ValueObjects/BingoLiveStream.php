<?php

namespace App\Domains\Games\Bingo\ValueObjects;

/**
 * Transmisión en vivo (audio/video) de una sala En Vivo: el presentador emite en
 * una plataforma externa (YouTube, Twitch o Vimeo) y la sala la incrusta.
 *
 * No se acepta una URL arbitraria: solo enlaces reconocibles de esas
 * plataformas, que se guardan en forma canónica y se convierten a la URL de
 * incrustación con un host fijo (la CSP solo permite esos hosts en frame-src).
 * Así un enlace malicioso nunca acaba dentro de un <iframe>.
 */
final class BingoLiveStream
{
    /** Forma canónica guardada, o null si está vacío o no es un enlace válido. */
    public static function canonical(?string $url) : ?string
    {
        $url = trim((string) $url);

        if ($url === '' || mb_strlen($url) > 255) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = preg_replace('/^(www\.|m\.)/', '', strtolower($parts['host'] ?? ''));
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);

        if ($host === 'youtu.be' && preg_match('#^/([A-Za-z0-9_-]{11})$#', $path, $m)) {
            return self::youtube($m[1]);
        }

        if ($host === 'youtube.com') {
            if (preg_match('#^/(?:live|embed|shorts)/([A-Za-z0-9_-]{11})$#', $path, $m)) {
                return self::youtube($m[1]);
            }

            if ($path === '/watch' && isset($query['v']) && is_string($query['v']) && preg_match('/^[A-Za-z0-9_-]{11}$/', $query['v'])) {
                return self::youtube($query['v']);
            }

            return null;
        }

        if ($host === 'twitch.tv' && preg_match('#^/([A-Za-z0-9_]{3,25})/?$#', $path, $m)) {
            return 'https://www.twitch.tv/' . strtolower($m[1]);
        }

        if (($host === 'vimeo.com' && preg_match('#^/(\d{6,12})/?$#', $path, $m))
            || ($host === 'player.vimeo.com' && preg_match('#^/video/(\d{6,12})/?$#', $path, $m))) {
            return 'https://vimeo.com/' . $m[1];
        }

        return null;
    }

    /** URL para el <iframe> a partir de la forma canónica; null si no hay transmisión. */
    public static function embedUrl(?string $stored, ?string $parentHost = null) : ?string
    {
        $canonical = self::canonical($stored);

        if ($canonical === null) {
            return null;
        }

        $parts = parse_url($canonical);
        $host = $parts['host'];
        $path = trim($parts['path'] ?? '', '/');

        if ($host === 'www.youtube.com') {
            parse_str($parts['query'] ?? '', $q);

            return 'https://www.youtube-nocookie.com/embed/' . $q['v'] . '?rel=0&modestbranding=1';
        }

        if ($host === 'www.twitch.tv') {
            // Twitch exige declarar el dominio que incrusta el reproductor.
            return $parentHost ? 'https://player.twitch.tv/?channel=' . $path . '&parent=' . rawurlencode($parentHost) : null;
        }

        return 'https://player.vimeo.com/video/' . $path;
    }

    public static function isValid(?string $url) : bool
    {
        return trim((string) $url) === '' || self::canonical($url) !== null;
    }

    public static function parentHost() : ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }

    private static function youtube(string $id) : string
    {
        return 'https://www.youtube.com/watch?v=' . $id;
    }
}
