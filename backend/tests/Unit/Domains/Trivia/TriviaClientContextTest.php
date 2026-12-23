<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Trivia;

use App\Domains\Games\Trivia\Services\TriviaClientContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TriviaClientContextTest extends TestCase
{
    #[Test]
    #[DataProvider('userAgents')]
    public function clasifica_el_dispositivo_por_user_agent(?string $ua, ?string $expected) : void
    {
        $this->assertSame($expected, TriviaClientContext::device($ua));
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    public static function userAgents() : array
    {
        return [
            'sin user-agent' => [null, null],
            'vacío' => ['  ', null],
            'iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit Mobile/15E148 Safari', 'mobile'],
            'android móvil' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit Chrome/120 Mobile Safari', 'mobile'],
            'android tablet' => ['Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit Chrome/120 Safari', 'tablet'],
            'ipad' => ['Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit Safari', 'tablet'],
            'escritorio' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit Chrome/120 Safari', 'desktop'],
            'otro' => ['curl/8.0', 'other'],
        ];
    }

    #[Test]
    public function el_retraso_nunca_es_negativo_y_resta_lo_reportado_por_el_cliente() : void
    {
        $this->assertSame(250, TriviaClientContext::netDelayMs(3250, 3000));
        $this->assertSame(0, TriviaClientContext::netDelayMs(2900, 3000));
        $this->assertSame(1200, TriviaClientContext::netDelayMs(1200, -5));
    }

    #[Test]
    public function solo_se_guardan_tipos_de_red_conocidos() : void
    {
        $this->assertSame('4g', TriviaClientContext::networkType('4g'));
        $this->assertSame('slow-2g', TriviaClientContext::networkType('slow-2g'));
        $this->assertNull(TriviaClientContext::networkType('5g'));
        $this->assertNull(TriviaClientContext::networkType(['4g']));
        $this->assertNull(TriviaClientContext::networkType(null));
    }
}
