<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Models\Games\Common\Utils\GameStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BingoDrawCapacityCommandTest extends TestCase
{
    use DatabaseTransactions;

    private string $previousSqlMode = '';

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $this->previousSqlMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        DB::statement("SET SESSION sql_mode = ''");
        if (! GameStatus::where('code', 'ACTIVE')->exists()) {
            GameStatus::create(['code' => 'ACTIVE', 'label' => 'ACTIVE']);
        }
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        // Salas ajenas ya presentes en la base de pruebas no deben contaminar el cálculo.
        DB::table('bingo_rooms_config')->update(['unix_date' => null]);
    }

    protected function tearDown() : void
    {
        DB::statement('SET SESSION sql_mode = ?', [$this->previousSqlMode]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    #[Test]
    public function a_slower_chip_interval_stretches_the_room_and_creates_overlap() : void
    {
        $start = now()->addMinutes(30)->timestamp;
        // 75 × 30 s = 2250 s: la segunda sala (20 min después) llega con la primera aún sorteando.
        $this->room($start, timeChip: 30);
        $this->room($start + 1200, timeChip: 30);

        $this->artisan('bingo:draw-capacity', ['--hours' => 6])->expectsOutputToContain('Pico de sorteos simultáneos: 2')->assertExitCode(0 + (config('bingo.draw_workers') < 3 ? 1 : 0));
    }

    #[Test]
    public function rooms_that_do_not_overlap_need_one_worker_plus_reserve() : void
    {
        $this->room(now()->addMinutes(30)->timestamp);
        $this->room(now()->addMinutes(30)->timestamp + 3600);

        config(['bingo.draw_workers' => 2]);
        $this->artisan('bingo:draw-capacity', ['--hours' => 6])
            ->expectsOutputToContain('Pico de sorteos simultáneos: 1')
            ->expectsOutputToContain('Workers recomendados: 2')
            ->assertSuccessful();
    }

    #[Test]
    public function simultaneous_rooms_set_the_peak_and_a_recovery_reserve_is_added() : void
    {
        $start = now()->addMinutes(30)->timestamp;
        // 75 fichas × 5 s = 375 s por ronda: las tres se solapan; la cuarta empieza 2 h después.
        $this->room($start);
        $this->room($start + 60);
        $this->room($start + 120);
        $this->room($start + 7200);

        config(['bingo.draw_workers' => 3]);
        $this->artisan('bingo:draw-capacity', ['--hours' => 6])
            ->expectsOutputToContain('Pico de sorteos simultáneos: 3')
            ->expectsOutputToContain('Workers recomendados: 4')
            ->expectsOutputToContain('Faltan workers')
            ->assertFailed();

        config(['bingo.draw_workers' => 4]);
        $this->artisan('bingo:draw-capacity', ['--hours' => 6])->expectsOutputToContain('cubren el pico')->assertSuccessful();
    }

    #[Test]
    public function the_memory_estimate_grows_with_the_cards_of_the_rooms_in_play() : void
    {
        $this->room(now()->addMinutes(30)->timestamp, maxCards: 10000);

        config(['bingo.draw_workers' => 3]);
        // 80 MB de base + 10 000 cartones × 4 KB ≈ 119 MB.
        $this->artisan('bingo:draw-capacity', ['--hours' => 6])->expectsOutputToContain('Memoria estimada en el pico: ~120 MB')->assertSuccessful();
    }

    #[Test]
    public function with_nothing_scheduled_it_reports_zero_and_succeeds() : void
    {
        $this->artisan('bingo:draw-capacity', ['--hours' => 2])->expectsOutputToContain('Pico de sorteos simultáneos: 0')->assertSuccessful();
    }

    private function room(int $unixDate, int $timeChip = 5, int $rounds = 1, int $maxCards = 0) : void
    {
        $id = (string) (940000000000000000 + random_int(1, 99999999));
        DB::table('bingo_rooms')->insert([
            'id' => $id, 'status_id' => GameStatus::where('code', 'ACTIVE')->value('id'), 'creator_user_id' => '1', 'paid_prizes' => 'N',
            'prize_pool' => 0, 'uuid_code' => 'CAP-' . $id, 'total_players' => 1, 'total_cards' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('bingo_rooms_config')->insert([
            'id' => (string) ((int) $id + 1), 'room_id' => $id, 'unix_date' => $unixDate, 'time_chip' => (string) $timeChip, 'rounds' => (string) $rounds,
            'game_variant' => BingoVariant::BINGO_75, 'draw_pacing' => 'AUTO', 'max_cards_to_start' => $maxCards, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
