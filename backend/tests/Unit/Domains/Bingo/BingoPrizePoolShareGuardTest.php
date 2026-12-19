<?php

namespace Tests\Unit\Domains\Bingo;

use App\Domains\Games\Bingo\Services\Room\BingoPrizePoolShareGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Validación de configuración de sala: RKE + sala + jackpot + red comercial
 * no puede superar 100 (el bote de cada venta sería negativo).
 */
class BingoPrizePoolShareGuardTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function un_reparto_viable_no_da_mensaje() : void
    {
        $this->assertNull(BingoPrizePoolShareGuard::violationMessage(10, 5, null));
    }

    #[Test]
    public function un_reparto_que_supera_100_da_un_mensaje_con_el_detalle() : void
    {
        $message = BingoPrizePoolShareGuard::violationMessage(60, 40, null);

        $this->assertNotNull($message);
        $this->assertStringContainsString('excede el 100%', $message);
        $this->assertStringContainsString('sala 60%', $message);
        $this->assertStringContainsString('jackpot 40%', $message);
    }

    #[Test]
    public function el_total_incluye_el_rke() : void
    {
        $c = BingoPrizePoolShareGuard::committed(10, 5, null);

        $this->assertEqualsWithDelta(15 + $c['rke'], $c['total'], 0.001);
        $this->assertGreaterThan(0, $c['rke']);
    }
}
