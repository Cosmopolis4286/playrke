<?php

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Jobs\StartBingoDrawJob;
use App\Models\Games\Common\Utils\GameStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Si hay más salas simultáneas que workers de 'bingo-draw', las últimas esperan en cola sin que
 * nadie lo note: el comando debe avisar una sola vez (por ventana) cuando una sala lleva demasiado
 * sin cantar su primera ficha, y seguir despachando el sorteo.
 */
class StartPendingDrawsLateStartAlertTest extends TestCase
{
    use DatabaseTransactions;

    private string $previousSqlMode = '';

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $this->previousSqlMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        DB::statement("SET SESSION sql_mode = ''");
        foreach (['ACTIVE', 'IN_PROGRESS'] as $code) {
            if (! GameStatus::where('code', $code)->exists()) {
                GameStatus::create(['code' => $code, 'label' => $code]);
            }
        }
        Queue::fake();
        config(['bingo.start_delay_alert_seconds' => 90]);
    }

    protected function tearDown() : void
    {
        DB::statement('SET SESSION sql_mode = ?', [$this->previousSqlMode]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    #[Test]
    public function a_room_far_past_its_start_time_raises_one_alert_and_is_still_dispatched() : void
    {
        $roomId = $this->room(startedSecondsAgo: 300);
        Log::spy();

        $this->artisan('bingo:start-pending-draws')->assertSuccessful();
        $this->artisan('bingo:start-pending-draws')->assertSuccessful();

        Log::shouldHaveReceived('critical')->withArgs(fn ($m, $ctx = []) => str_contains($m, 'Sala sin iniciar') && ($ctx['room_id'] ?? null) == $roomId)->once();
        Queue::assertPushed(StartBingoDrawJob::class);
    }

    #[Test]
    public function a_room_only_slightly_late_does_not_alert() : void
    {
        $this->room(startedSecondsAgo: 20);
        Log::spy();

        $this->artisan('bingo:start-pending-draws')->assertSuccessful();

        Log::shouldNotHaveReceived('critical');
    }

    #[Test]
    public function the_alert_can_be_disabled_with_zero() : void
    {
        config(['bingo.start_delay_alert_seconds' => 0]);
        $this->room(startedSecondsAgo: 900);
        Log::spy();

        $this->artisan('bingo:start-pending-draws')->assertSuccessful();

        Log::shouldNotHaveReceived('critical');
    }

    private function room(int $startedSecondsAgo) : string
    {
        $roomId = (string) (920000000000000000 + random_int(1, 9999999));
        Cache::forget("bingo:room:{$roomId}:late-start-alert");
        DB::table('bingo_rooms')->insert([
            'id' => $roomId, 'status_id' => GameStatus::where('code', 'ACTIVE')->value('id'), 'creator_user_id' => '1',
            'paid_prizes' => 'N', 'prize_pool' => 0, 'uuid_code' => 'LATE-' . $roomId, 'total_players' => 1, 'total_cards' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('bingo_rooms_config')->insert([
            'id' => (string) ((int) $roomId + 1), 'room_id' => $roomId, 'unix_date' => now()->subSeconds($startedSecondsAgo)->timestamp,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('bingo_room_users')->insert([
            'id' => (string) ((int) $roomId + 2), 'room_id' => $roomId, 'user_id' => '100001', 'role' => 'PLAYER',
            'cards_purchased' => 0, 'automarker' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $roomId;
    }
}
