<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Los filtros por rango dan exactamente las mismas filas que whereDate/whereYear/whereMonth. */
class DateFiltersTest extends TestCase
{
    private const T = 'date_filters_probe';

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('DROP TABLE IF EXISTS ' . self::T);
        DB::statement('CREATE TABLE ' . self::T . ' (id INT AUTO_INCREMENT PRIMARY KEY, at TIMESTAMP NULL, d DATE NULL, KEY(at))');
        foreach (['2026-02-28 23:59:59', '2026-03-01 00:00:00', '2026-03-01 12:00:00', '2026-03-31 23:59:59', '2026-04-01 00:00:00', '2025-03-15 08:00:00', '2026-12-31 23:59:59', '2027-01-01 00:00:00'] as $at) {
            DB::table(self::T)->insert(['at' => $at, 'd' => substr($at, 0, 10)]);
        }
    }

    protected function tearDown() : void
    {
        DB::statement('DROP TABLE IF EXISTS ' . self::T);
        parent::tearDown();
    }

    #[Test]
    public function a_closed_range_matches_and_a_datetime_string_uses_its_day() : void
    {
        $this->assertSame(
            $this->ids($this->t()->whereDate('at', '>=', '2026-03-01')->whereDate('at', '<=', '2026-03-31')),
            $this->ids($this->t()->whereFromDay('at', '2026-03-01')->whereUntilDay('at', '2026-03-31')),
        );
        $this->assertSame($this->ids($this->t()->whereOnDay('at', '2026-03-01')), $this->ids($this->t()->whereOnDay('at', '2026-03-01 23:30:00')));
    }

    #[Test]
    public function an_unreadable_date_falls_back_to_where_date_instead_of_throwing() : void
    {
        $this->assertSame($this->ids($this->t()->whereDate('at', 'no-es-fecha')), $this->ids($this->t()->whereOnDay('at', 'no-es-fecha')));
    }

    #[Test]
    public function in_month_matches_year_and_month_including_year_boundaries() : void
    {
        foreach ([[2026, 3], [2026, 12], [2027, 1], [2025, 3], [2026, 2]] as [$y, $m]) {
            $this->assertSame($this->ids($this->t()->whereYear('at', $y)->whereMonth('at', $m)), $this->ids($this->t()->whereInMonth('at', $y, $m)), "$y-$m");
        }
    }

    #[Test]
    public function on_from_until_match_where_date_for_strings_and_carbon_on_timestamp_and_date_columns() : void
    {
        foreach (['at', 'd'] as $col) {
            foreach (['2026-03-01', '2026-03-31', '2026-02-28', '2030-01-01', Carbon::parse('2026-12-31 15:00:00')] as $day) {
                $this->assertSame($this->ids($this->t()->whereDate($col, $day)), $this->ids($this->t()->whereOnDay($col, $day)), "on $col");
                $this->assertSame($this->ids($this->t()->whereDate($col, '>=', $day)), $this->ids($this->t()->whereFromDay($col, $day)), "from $col");
                $this->assertSame($this->ids($this->t()->whereDate($col, '<=', $day)), $this->ids($this->t()->whereUntilDay($col, $day)), "until $col");
            }
        }
    }

    #[Test]
    public function the_column_is_not_wrapped_in_a_function() : void
    {
        $sql = strtolower($this->t()->whereOnDay('at', '2026-03-01')->whereFromDay('at', '2026-03-01')->whereUntilDay('at', '2026-03-31')->whereInMonth('at', 2026, 3)->toSql());

        $this->assertStringNotContainsString('date(', $sql);
        $this->assertStringNotContainsString('year(', $sql);
        $this->assertStringNotContainsString('month(', $sql);
    }

    private function ids($query) : array
    {
        return $query->orderBy('id')->pluck('id')->all();
    }

    private function t()
    {
        return DB::table(self::T);
    }
}
