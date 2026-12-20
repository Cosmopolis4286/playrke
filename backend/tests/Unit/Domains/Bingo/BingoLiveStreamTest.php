<?php

namespace Tests\Unit\Domains\Bingo;

use App\Domains\Games\Bingo\ValueObjects\BingoLiveStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class BingoLiveStreamTest extends TestCase
{
    #[Test]
    #[DataProvider('validLinks')]
    public function reconoce_enlaces_de_las_plataformas_permitidas(string $input, string $canonical, ?string $embed) : void
    {
        $this->assertSame($canonical, BingoLiveStream::canonical($input));
        $this->assertSame($embed, BingoLiveStream::embedUrl($input, 'playrke.test'));
    }

    #[Test]
    #[DataProvider('invalidLinks')]
    public function rechaza_todo_lo_que_no_sea_un_enlace_conocido(string $input) : void
    {
        $this->assertNull(BingoLiveStream::canonical($input));
        $this->assertNull(BingoLiveStream::embedUrl($input, 'playrke.test'));
        $this->assertFalse(BingoLiveStream::isValid($input));
    }

    #[Test]
    public function vacio_es_valido_y_no_incrusta_nada() : void
    {
        $this->assertTrue(BingoLiveStream::isValid(null));
        $this->assertTrue(BingoLiveStream::isValid('  '));
        $this->assertNull(BingoLiveStream::embedUrl(null));
    }

    #[Test]
    public function twitch_sin_dominio_padre_no_incrusta() : void
    {
        $this->assertNull(BingoLiveStream::embedUrl('https://twitch.tv/playrke', null));
    }

    public static function invalidLinks() : array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'otro host' => ['https://evil.example/watch?v=dQw4w9WgXcQ'],
            'host con prefijo engañoso' => ['https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ'],
            'credenciales' => ['https://user:pass@www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'id de video inválido' => ['https://www.youtube.com/watch?v=corto'],
            'canal de youtube' => ['https://www.youtube.com/@canal'],
            'twitch con ruta extra' => ['https://www.twitch.tv/canal/videos'],
            'vimeo no numérico' => ['https://vimeo.com/abc'],
            'texto libre' => ['mira mi transmision'],
        ];
    }

    public static function validLinks() : array
    {
        $yt = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $ytEmbed = 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?rel=0&modestbranding=1';

        return [
            'youtube watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10', $yt, $ytEmbed],
            'youtu.be' => ['https://youtu.be/dQw4w9WgXcQ', $yt, $ytEmbed],
            'youtube live' => ['https://m.youtube.com/live/dQw4w9WgXcQ', $yt, $ytEmbed],
            'twitch' => ['http://twitch.tv/PlayRKE', 'https://www.twitch.tv/playrke', 'https://player.twitch.tv/?channel=playrke&parent=playrke.test'],
            'vimeo' => ['https://vimeo.com/123456789', 'https://vimeo.com/123456789', 'https://player.vimeo.com/video/123456789'],
            'vimeo player' => ['https://player.vimeo.com/video/123456789', 'https://vimeo.com/123456789', 'https://player.vimeo.com/video/123456789'],
        ];
    }
}
