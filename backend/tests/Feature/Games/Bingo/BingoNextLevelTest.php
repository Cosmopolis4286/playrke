<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Services\Game\BingoDrawFairness;
use App\Domains\Games\Bingo\Services\Game\BingoStartStats;
use App\Domains\Games\Bingo\Services\History\BingoLeagueService;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BingoNextLevelTest extends TestCase
{
    use DatabaseTransactions;

    private static int $seq = 0;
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
        Cache::flush();
    }

    protected function tearDown() : void
    {
        DB::statement('SET SESSION sql_mode = ?', [$this->previousSqlMode]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    #[Test]
    public function al_terminar_la_ronda_se_revela_la_semilla_y_cada_ficha_se_verifica() : void
    {
        $round = $this->round();
        $fair = app(BingoDrawFairness::class);
        $this->drawChips($round, 12);

        $round->update(['status' => 'FINISHED']);

        $summary = $fair->summary($round->fresh(), 'BINGO_75');
        $this->assertTrue($summary['commitment_valid']);
        $this->assertSame(12, $summary['verified']);
        $this->assertSame(0, $summary['mismatched']);
        $this->assertSame(0, $summary['manual']);
        $this->assertSame(hash('sha256', $summary['seed']), $summary['commitment']);
    }

    #[Test]
    public function avisa_una_sola_vez_a_quien_tiene_cartones_en_una_sala_que_empieza_pronto() : void
    {
        $player = User::factory()->create();
        $this->roomStartingIn(5, (int) $player->id, 'ROOM-SOON');
        $this->roomStartingIn(60, (int) $player->id, 'ROOM-LATER');

        $this->artisan('bingo:notify-starting-soon')->assertSuccessful();
        $this->artisan('bingo:notify-starting-soon')->assertSuccessful();

        $notes = Notification::where('user_id', $player->id)->where('type', 'BINGO_STARTING_SOON')->get();
        $this->assertCount(1, $notes, 'Una sola vez, y solo la sala que empieza dentro de la ventana.');
        $this->assertStringContainsString('ROOM-SOON', $notes->first()->message);
    }

    #[Test]
    public function el_aviso_se_apaga_con_cero_minutos() : void
    {
        config(['bingo.start_reminder_minutes' => 0]);
        $player = User::factory()->create();
        $this->roomStartingIn(5, (int) $player->id, 'ROOM-OFF');

        $this->artisan('bingo:notify-starting-soon')->assertSuccessful();

        $this->assertSame(0, Notification::where('user_id', $player->id)->where('type', 'BINGO_STARTING_SOON')->count());
    }

    #[Test]
    public function el_compromiso_se_publica_una_vez_y_la_semilla_no_se_ve_hasta_terminar() : void
    {
        $round = $this->round();
        $fair = app(BingoDrawFairness::class);

        $first = $fair->commit((string) $round->id);
        $this->assertSame($first, $fair->commit((string) $round->id), 'Idempotente.');
        $this->assertSame(64, strlen((string) $first));

        $this->drawChips($round, 5);
        $summary = $fair->summary($round->fresh(), 'BINGO_75');
        $this->assertSame($first, $summary['commitment']);
        $this->assertFalse($summary['revealed']);
        $this->assertArrayNotHasKey('seed', $summary);
        $this->assertNull($round->fresh()->draw_seed, 'Durante la ronda la semilla no está en la base.');
        $this->assertArrayNotHasKey('draw_seed', $round->fresh()->toArray());
    }

    // ── Retraso de inicio ─────────────────────────────────────────────────

    #[Test]
    public function el_retraso_de_inicio_se_cuenta_por_dia() : void
    {
        $room = new BingoRoom;
        $room->id = '1';
        $room->setRelation('config', new \App\Domains\Games\Bingo\Models\Room\BingoRoomConfig(['unix_date' => time() - 70]));

        BingoStartStats::record($room);

        $day = now()->format('Y-m-d');
        $this->assertSame(1, BingoStartStats::get('starts', $day));
        $this->assertGreaterThanOrEqual(70, BingoStartStats::get('delay_sum', $day));
        $this->assertSame(1, BingoStartStats::get('over_15s', $day));
        $this->assertSame(1, BingoStartStats::get('over_60s', $day));
    }

    #[Test]
    public function la_derivacion_es_determinista_y_cubre_todas_las_fichas() : void
    {
        $seed = str_repeat('ab', 32);
        $this->assertSame(
            BingoDrawFairness::index($seed, 1, 75),
            BingoDrawFairness::index($seed, 1, 75),
        );

        $seen = [];
        for ($a = 1; $a <= 2000; $a++) {
            $seen[BingoDrawFairness::index($seed, $a, 75)] = true;
        }
        $this->assertCount(75, $seen, 'Todos los índices son alcanzables.');
    }

    // ── Liga y racha ──────────────────────────────────────────────────────

    #[Test]
    public function la_liga_ordena_por_salas_ganadas_y_no_expone_ids_ni_datos_personales() : void
    {
        $a = User::factory()->create(['username' => 'liga_a', 'first_name' => 'Nombre', 'email' => 'liga_a@example.test']);
        $b = User::factory()->create(['username' => 'liga_b']);
        foreach ([[$a, 'N', '901'], [$a, 'N', '902'], [$b, 'Y', '903']] as $i => [$u, $win, $room]) {
            DB::table('bingo_room_users')->insert(['id' => (string) (940000000000000000 + $i), 'room_id' => $room, 'user_id' => (string) $u->id, 'role' => 'PLAYER', 'cards_purchased' => 2, 'winner' => $win, 'created_at' => now(), 'updated_at' => now()]);
        }

        $res = app(BingoLeagueService::class)->weekly((string) $a->id);

        $this->assertSame('liga_b', $res['top'][0]['username']);
        $this->assertSame(1, $res['top'][0]['rooms_won']);
        $this->assertTrue($res['top'][1]['is_me']);
        $this->assertSame(2, $res['me']['rooms_played']);
        $json = json_encode($res);
        $this->assertStringNotContainsString('Nombre', $json);
        $this->assertStringNotContainsString('liga_a@example.test', $json);
        $this->assertStringNotContainsString('user_id', $json);
    }

    #[Test]
    public function la_racha_cuenta_dias_seguidos_hasta_hoy_o_ayer() : void
    {
        $u = User::factory()->create();
        foreach ([0, 1, 2, 4] as $i => $daysAgo) {
            DB::table('bingo_room_users')->insert(['id' => (string) (950000000000000000 + $i), 'room_id' => (string) (960000 + $i), 'user_id' => (string) $u->id, 'role' => 'PLAYER', 'cards_purchased' => 1, 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()]);
        }

        $this->assertSame(3, app(BingoLeagueService::class)->streakDays((string) $u->id), 'Hoy, ayer y anteayer; el hueco corta la racha.');
    }

    #[Test]
    public function la_vista_de_sorteos_en_vivo_exige_permiso_y_solo_trae_numeros() : void
    {
        $role = Role::where('name', 'admin')->first() ?? tap(new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'admin', 'type' => 'web']), function($r) {
            $r->id = Role::generateSnowflakeId();
            $r->save();
        });
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->givePermissionTo('users.view');
        $admin->givePermissionTo('audit.view');

        $res = $this->actingAs($admin)->getJson('/admin/bingo-live-ops/overview')->assertOk();
        $this->assertCount(14, $res->json('by_day'));
        $this->assertSame(3, $res->json('now.draw_workers'));

        $plain = User::factory()->create();
        $plain->assignRole('admin');
        $plain->givePermissionTo('users.view');
        $this->actingAs($plain)->getJson('/admin/bingo-live-ops/overview')->assertForbidden();
    }

    #[Test]
    public function sin_semilla_en_la_cache_el_sorteo_sigue_pero_la_ficha_no_es_verificable() : void
    {
        $round = $this->round();
        $fair = app(BingoDrawFairness::class);
        $fair->commit((string) $round->id);
        Cache::flush();   // Redis perdió la semilla a mitad de ronda

        $this->assertNull($fair->pick((string) $round->id, 75, []), 'El llamador cae a random_int.');
    }

    #[Test]
    public function una_ficha_alterada_o_manual_se_detecta() : void
    {
        $round = $this->round();
        $fair = app(BingoDrawFairness::class);
        $chips = $this->drawChips($round, 6);
        $round->update(['status' => 'FINISHED']);

        $swap = BingoDraw::where('round_id', (string) $round->id)->orderBy('time')->get();
        $other = collect(range(1, 75))->diff($chips)->first();
        $swap[2]->update(['chip' => (string) $other]);            // alterada
        $swap[4]->update(['pick_attempt' => null]);                 // a mano

        $summary = $fair->summary($round->fresh(), 'BINGO_75');
        $this->assertSame(1, $summary['mismatched']);
        $this->assertSame(1, $summary['manual']);
        $this->assertSame(4, $summary['verified']);
    }

    /** @return int[] chips */
    private function drawChips(BingoRound $round, int $count) : array
    {
        $fair = app(BingoDrawFairness::class);
        $drawn = [];
        for ($i = 1; $i <= $count; $i++) {
            $pick = $fair->pick((string) $round->id, 75, $drawn);
            $this->assertNotNull($pick);
            BingoDraw::create(['room_id' => (string) $round->room_id, 'round_id' => (string) $round->id, 'chip' => (string) $pick['chip'], 'code' => 'B' . $pick['chip'], 'time' => $i, 'status' => 'FINISHED', 'pick_attempt' => $pick['attempt']]);
            $drawn[] = $pick['chip'];
        }

        return $drawn;
    }

    // ── Recordatorio de inicio ────────────────────────────────────────────

    private function roomStartingIn(int $minutes, int $playerUserId, string $uuid) : string
    {
        $roomId = (string) (930000000000000000 + (++self::$seq));
        $statusId = GameStatus::where('code', 'ACTIVE')->value('id');
        DB::table('bingo_rooms')->insert(['id' => $roomId, 'status_id' => $statusId, 'creator_user_id' => '1', 'paid_prizes' => 'N', 'prize_pool' => 0, 'uuid_code' => $uuid, 'total_players' => 1, 'total_cards' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('bingo_rooms_config')->insert(['id' => (string) ((int) $roomId + 500000), 'room_id' => $roomId, 'unix_date' => time() + $minutes * 60, 'created_at' => now(), 'updated_at' => now()]);
        $roomUserId = (string) ((int) $roomId + 800000);
        DB::table('bingo_room_users')->insert(['id' => $roomUserId, 'room_id' => $roomId, 'user_id' => (string) $playerUserId, 'role' => 'PLAYER', 'cards_purchased' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('bingo_cards')->insert([
            'id' => (string) ((int) $roomId + 1000000), 'room_id' => $roomId, 'creator_user_id' => (string) $playerUserId, 'room_user_id' => $roomUserId, 'currency_id' => '1',
            'serial_number' => 'S-' . $roomId, 'card_numbers' => json_encode(['B' => [1]]), 'card_hash' => hash('sha256', $roomId), 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $roomId;
    }

    // ── Sorteo verificable ────────────────────────────────────────────────

    private function round() : BingoRound
    {
        $id = (string) (920000000000000000 + (++self::$seq));
        DB::table('bingo_rounds')->insert([
            'id' => $id, 'room_id' => $id, 'room_config_id' => $id, 'round' => 1, 'prize_type' => 'PCT',
            'bingo_pattern_id' => $id, 'status' => 'IN_PROGRESS', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return BingoRound::find($id);
    }
}
