<?php

namespace Tests\Unit\Domains\Stop;

use App\Domains\Games\Stop\Services\StopLetterPicker;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StopLocaleTest extends TestCase
{
    #[Test]
    public function an_unknown_locale_falls_back_to_the_default_letters() : void
    {
        $this->assertNotSame('', (new StopLetterPicker)->pick([], false, 'xx'));
    }

    #[Test]
    public function the_enye_only_exists_in_spanish_rooms() : void
    {
        $picker = new StopLetterPicker;
        $all = fn (string $locale) => array_map(fn () => $picker->pick([], true, $locale), range(1, 400));

        $this->assertNotContains('Ñ', $all('en'));
        $this->assertContains('Ñ', $all('es'));
    }
}
