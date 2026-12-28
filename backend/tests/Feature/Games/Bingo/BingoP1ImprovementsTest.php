<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Events\BingoPlayersProgress;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomMetricsSynchronizer;
use App\Models\Games\Common\Utils\GameStatus;
use ArrayObject;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class BingoP1ImprovementsTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function a_missing_heartbeat_is_only_stale_if_it_stays_missing_longer_than_the_margin() : void
    {
        Cache::flush();
        $stale = new ReflectionMethod(\App\Domains\Games\Bingo\Services\Game\BingoDrawHeartbeat::class, 'isStale');
        $service = app(\App\Domains\Games\Bingo\Services\Game\BingoDrawHeartbeat::class);
        $this->travelTo(now());

        // Primera vez que falta: puede ser el instante entre tomar el lock y el primer latido → no se roba.
        $this->assertFalse($stale->invoke($service, '777', 10));

        // Pasado el margen (3 × intervalo + 60 s) sin que el dueño vuelva a latir → el sorteo se retoma.
        $this->travel(60 + 30 + 5)->seconds();
        $this->assertTrue($stale->invoke($service, '777', 10));

        // Si el dueño vuelve a latir, se limpia la ausencia y se evalúa con el latido real.
        Cache::put('bingo:draw-heartbeat:777', now()->timestamp, 3600);
        $this->assertFalse($stale->invoke($service, '777', 10));
        $this->assertNull(Cache::get('bingo:draw-heartbeat-missing:777'));
    }

    #[Test]
    public function players_progress_event_only_carries_the_closest_players_and_the_total() : void
    {
        config(['bingo.players_progress_limit' => 3]);
        $players = array_map(fn (int $i) => ['user_id' => $i, 'user_name' => "Real {$i}", 'missing' => $i], range(1, 10));

        $payload = (new BingoPlayersProgress(5, $players))->broadcastWith();

        $this->assertCount(3, $payload['players']);
        $this->assertSame(10, $payload['total']);
        $this->assertSame([1, 2, 3], array_column($payload['players'], 'missing'), 'Se conservan los más cercanos a ganar');
        $this->assertSame(['Jugador 1', 'Jugador 2', 'Jugador 3'], array_column($payload['players'], 'user_name'), 'Siguen anonimizados');
    }

    #[Test]
    public function sync_room_metrics_with_days_skips_old_closed_rooms_but_keeps_recent_and_open_ones() : void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['ACTIVE', 'INACTIVE'] as $code) {
            if (! GameStatus::where('code', $code)->exists()) {
                GameStatus::create(['code' => $code, 'label' => $code]);
            }
        }
        $oldClosed = $this->room('INACTIVE', now()->subDays(30));
        $recentClosed = $this->room('INACTIVE', now());
        $oldOpen = $this->room('ACTIVE', now()->subDays(30));

        $seen = new ArrayObject;
        $this->app->instance(BingoRoomMetricsSynchronizer::class, new class($seen) extends BingoRoomMetricsSynchronizer
        {
            public function __construct(private ArrayObject $seen)
            {
            }

            public function synchronize(BingoRoom|string $room, ?string $excludeLotId = null) : array
            {
                $this->seen[] = (string) ($room instanceof BingoRoom ? $room->id : $room);

                return ['total_players' => 0, 'total_cards' => 0, 'financials_reconciled' => true];
            }
        });

        $this->artisan('bingo:sync-room-metrics', ['--days' => 3])->assertSuccessful();
        $this->assertContains($recentClosed, $seen->getArrayCopy());
        $this->assertContains($oldOpen, $seen->getArrayCopy(), 'Las salas abiertas se reconcilian aunque sean antiguas');
        $this->assertNotContains($oldClosed, $seen->getArrayCopy());

        $seen->exchangeArray([]);
        $this->artisan('bingo:sync-room-metrics')->assertSuccessful();
        $this->assertContains($oldClosed, $seen->getArrayCopy(), 'Sin --days se recorren todas');
    }

    #[Test]
    public function the_metrics_and_audit_commands_are_scheduled_daily_and_registered_in_the_panel() : void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);

        $this->assertTrue($commands->contains(fn ($c) => str_contains($c, 'bingo:sync-room-metrics') && str_contains($c, '--days=3')));
        $this->assertTrue($commands->contains(fn ($c) => str_contains($c, 'bingo:audit-prize-pool-shares')));

        $seeder = (string) file_get_contents(database_path('seeders/ScheduledCommandSeeder.php'));
        $this->assertStringContainsString("'command' => 'bingo:sync-room-metrics'", $seeder);
        $this->assertStringContainsString("'command' => 'bingo:audit-prize-pool-shares'", $seeder);
    }

    private function room(string $status, \Illuminate\Support\Carbon $updatedAt) : string
    {
        $id = (string) (930000000000000000 + random_int(1, 99999999));
        DB::table('bingo_rooms')->insert([
            'id' => $id, 'status_id' => GameStatus::where('code', $status)->value('id'), 'creator_user_id' => '1', 'paid_prizes' => 'N',
            'prize_pool' => 0, 'uuid_code' => 'SYNC-' . $id, 'total_players' => 0, 'total_cards' => 0, 'created_at' => $updatedAt, 'updated_at' => $updatedAt,
        ]);

        return $id;
    }
}
