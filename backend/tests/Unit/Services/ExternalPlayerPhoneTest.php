<?php

namespace Tests\Unit\Services;

use App\Services\Roles\Player\External\ExternalPlayerPhone;
use PHPUnit\Framework\TestCase;

class ExternalPlayerPhoneTest extends TestCase
{
    public function test_keeps_long_numbers_up_to_the_column_width_instead_of_cutting_at_14() : void
    {
        $normalized = ExternalPlayerPhone::normalize('+5491155556666777');

        $this->assertSame('+5491155556666777', $normalized);
        $this->assertSame(20, strlen(ExternalPlayerPhone::normalize('+' . str_repeat('1', 40))));
    }

    public function test_lookup_variants_include_the_canonical_and_the_raw_legacy_value() : void
    {
        $this->assertSame(['+584121234567', '+58 412 1234567'], ExternalPlayerPhone::lookupVariants('+58 412 1234567'));
        $this->assertSame(['+584121234567'], ExternalPlayerPhone::lookupVariants('+584121234567'));
        $this->assertSame([], ExternalPlayerPhone::lookupVariants(null));
    }

    public function test_normalizes_formatting_to_a_canonical_value() : void
    {
        $this->assertSame('+584121234567', ExternalPlayerPhone::normalize('+58 412-123 4567'));
        $this->assertSame('+584121234567', ExternalPlayerPhone::normalize(' +58 (412) 123-4567 '));
        $this->assertSame('04121234567', ExternalPlayerPhone::normalize('0412 123 4567'));
    }
}
