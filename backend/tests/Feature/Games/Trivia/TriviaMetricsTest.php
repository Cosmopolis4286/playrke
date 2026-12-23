<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Models\Games\Trivia\TriviaParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Métricas de Trivia: calidad de preguntas, embudo, economía y disputas. */
class TriviaMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private function admin() : User
    {
        Permission::firstOrCreate(['name' => 'games.trivia.rooms.manage', 'guard_name' => 'web']);
        $u = User::factory()->create();
        $u->givePermissionTo('games.trivia.rooms.manage');

        return $u;
    }

    private function room(array $extra = []) : TriviaRoom
    {
        return TriviaRoom::create(array_merge([
            'code' => 'TM' . strtoupper(substr(uniqid(), -6)), 'title' => 'Sala métricas', 'host_id' => '1',
            'status' => 'closed', 'max_players' => 10, 'question_count' => 2, 'time_per_question' => 15, 'category' => 'Historia',
        ], $extra));
    }

    private function answers(string $questionId, int $n, int $option, bool $correct) : void
    {
        $room = $this->room(['status' => 'playing']);
        $games = [];
        for ($g = 0; $g < 5; $g++) {
            $games[$g] = (string) TriviaGame::create([
                'room_id' => $room->id, 'game_code' => strtoupper(substr(uniqid(), -6)) . $g, 'status' => 'finished',
                'total_questions' => 1, 'time_per_question' => 15, 'player_count' => 1,
            ])->id;
        }
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = [
                'id' => TriviaGame::generateSnowflakeId(), 'game_id' => $games[$i % 5], 'player_id' => 'P' . $i, 'question_id' => $questionId,
                'selected_option_index' => $option, 'is_correct' => $correct, 'points_earned' => $correct ? 100 : 0,
                'response_time_ms' => 2000, 'is_late' => false, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::connection('pgsql_trivia')->table('trivia_answers')->insert($rows);
    }

    #[Test]
    public function el_banco_de_preguntas_marca_muy_faciles_y_claves_dudosas() : void
    {
        $easy = TriviaQuestion::create(['question_text' => 'Fácil', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true, 'category' => 'Historia', 'difficulty' => 'easy']);
        $dudosa = TriviaQuestion::create(['question_text' => 'Clave dudosa', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true, 'category' => 'Historia']);
        $this->answers((string) $easy->id, 40, 0, true);
        $this->answers((string) $dudosa->id, 35, 2, false);
        $this->answers((string) $dudosa->id, 5, 0, true);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/questions')->assertOk();

        $this->assertSame(2, $res->json('questions_answered'));
        $this->assertSame(2, $res->json('flagged'));
        $rows = collect($res->json('questions'))->keyBy('question_id');
        $this->assertSame(['too_easy'], $rows[(string) $easy->id]['flags']);
        $this->assertSame(['suspect_key'], $rows[(string) $dudosa->id]['flags']);
        $this->assertEquals(100.0, $rows[(string) $easy->id]['correct_pct']);
        $this->assertSame(2, $rows[(string) $dudosa->id]['top_option']);
    }

    #[Test]
    public function el_embudo_cuenta_inscritos_pagos_abandonos_y_ganadores() : void
    {
        $room = $this->room();
        $mk = fn (string $uid, array $x = []) => TriviaParticipant::create(array_merge(['room_id' => $room->id, 'user_id' => $uid, 'status' => 'confirmed', 'confirmed_at' => now(), 'paid_amount_usd' => 2], $x));
        $mk('1');
        $mk('2', ['status' => 'winner', 'prize_won' => 5, 'prize_status' => 'claimed']);
        $mk('3', ['status' => 'abandoned', 'confirmed_at' => null, 'left_at' => now()]);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/funnel')->assertOk();
        $steps = collect($res->json('funnel'))->keyBy('step');
        $this->assertSame(3, $steps['registered']['count']);
        $this->assertSame(2, $steps['confirmed']['count']);
        $this->assertSame(1, $steps['won']['count']);
        $this->assertSame(1, $res->json('lobby_abandoned'));
    }

    #[Test]
    public function la_economia_calcula_entradas_premios_y_margen_por_sala() : void
    {
        $room = $this->room(['max_players' => 4, 'sponsor_prize' => 0]);
        $mk = fn (string $uid, array $x = []) => TriviaParticipant::create(array_merge(['room_id' => $room->id, 'user_id' => $uid, 'status' => 'playing', 'paid_amount_usd' => 5], $x));
        $mk('1');
        $mk('2', ['status' => 'winner', 'prize_won' => 8, 'prize_status' => 'claimed']);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/economy')->assertOk();
        $this->assertSame(1, $res->json('rooms_closed'));
        $this->assertEquals(10.0, $res->json('totals.entries_usd'));
        $this->assertEquals(8.0, $res->json('totals.prizes_usd'));
        $this->assertEquals(2.0, $res->json('totals.margin_usd'));
        $this->assertEquals(50.0, $res->json('rooms.0.occupancy_pct'));
    }

    #[Test]
    public function una_disputa_guarda_codigo_motivo_y_se_resume() : void
    {
        $admin = $this->admin();
        $admin->assignRole(\App\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'], ['prefix' => 'ADMIN', 'type' => 'web'])->name);
        $room = $this->room();
        $p = TriviaParticipant::create(['room_id' => $room->id, 'user_id' => (string) $admin->id, 'status' => 'winner', 'prize_won' => 5, 'prize_status' => 'claimed']);

        // Sin wallet activa la reversión queda pendiente, pero la disputa debe quedar registrada.
        $this->actingAs($admin)->post("/trivia-rooms/{$room->id}/participants/{$p->id}/dispute", [
            'reason' => 'La clave de la pregunta estaba mal cargada.', 'reason_code' => 'wrong_answer_key',
        ]);

        $fresh = $p->fresh();
        $this->assertSame('disputed', $fresh->prize_status);
        $this->assertSame('wrong_answer_key', $fresh->dispute_reason_code);
        $this->assertSame((string) $admin->id, $fresh->disputed_by_user_id);
        $this->assertNotNull($fresh->disputed_at);

        $res = $this->actingAs($admin)->getJson('/trivia/metrics/disputes')->assertOk();
        $this->assertSame(1, $res->json('total'));
        $this->assertSame('wrong_answer_key', $res->json('by_code.0.code'));
    }


    #[Test]
    public function los_powerups_miden_uso_origen_y_acierto_en_la_pregunta() : void
    {
        $q = TriviaQuestion::create(['question_text' => 'Q', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true]);
        $room = $this->room();
        $game = TriviaGame::create(['room_id' => $room->id, 'game_code' => 'PU' . strtoupper(substr(uniqid(), -4)), 'status' => 'finished', 'total_questions' => 1, 'time_per_question' => 15, 'player_count' => 2]);
        $pg = DB::connection('pgsql_trivia');
        foreach (['1' => true, '2' => false] as $uid => $correct) {
            TriviaParticipant::create(['room_id' => $room->id, 'user_id' => $uid, 'status' => $correct ? 'winner' : 'playing', 'prize_won' => $correct ? 5 : 0]);
            $pg->table('trivia_answers')->insert([
                'id' => TriviaGame::generateSnowflakeId(), 'game_id' => $game->id, 'player_id' => $uid, 'question_id' => $q->id,
                'selected_option_index' => $correct ? 0 : 1, 'is_correct' => $correct, 'points_earned' => 0, 'response_time_ms' => 1500,
                'is_late' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $pg->table('trivia_powerup_uses')->insert([
            ['id' => TriviaGame::generateSnowflakeId(), 'game_id' => $game->id, 'room_id' => $room->id, 'user_id' => '1', 'question_id' => $q->id, 'type' => 'fifty_fifty', 'source' => 'free', 'created_at' => now()],
            ['id' => TriviaGame::generateSnowflakeId(), 'game_id' => $game->id, 'room_id' => $room->id, 'user_id' => '1', 'question_id' => $q->id, 'type' => 'double_points', 'source' => 'ticket', 'created_at' => now()],
        ]);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/powerups')->assertOk();
        $this->assertSame(2, $res->json('total_uses'));
        $this->assertEquals(50.0, $res->json('ticket_pct'));
        $fifty = collect($res->json('by_type'))->firstWhere('type', 'fifty_fifty');
        $this->assertEquals(100.0, $fifty['correct_pct']);
        $this->assertEquals(50.0, $fifty['lift_pts']);
        $this->assertSame(1, $res->json('players_vs_winners.used.players'));
        $this->assertEquals(100.0, $res->json('players_vs_winners.used.win_pct'));
        $this->assertEquals(0.0, $res->json('players_vs_winners.not_used.win_pct'));
    }

    #[Test]
    public function la_retencion_cuenta_jugadores_nuevos_y_si_volvieron() : void
    {
        $r1 = $this->room();
        $r2 = $this->room();
        $mk = fn (string $uid, TriviaRoom $room, $at, float $paid = 0) => tap(TriviaParticipant::create(['room_id' => $room->id, 'user_id' => $uid, 'status' => 'playing', 'paid_amount_usd' => $paid]),
            fn ($p) => DB::connection('pgsql_trivia')->table('trivia_participants')->where('id', $p->id)->update(['created_at' => $at]));
        $mk('10', $r1, now()->subDays(20), 2);   // vuelve a los 3 días
        $mk('10', $r2, now()->subDays(17));
        $mk('11', $r1, now()->subDays(20));      // nunca vuelve
        $mk('12', $r1, now()->subDays(2));       // aún no cumple los 7 días

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/retention?from=' . now()->subDays(30)->toDateString())->assertOk();
        $this->assertSame(3, $res->json('totals.new_players'));
        $this->assertSame(2, $res->json('totals.d7.eligible'));
        $this->assertSame(1, $res->json('totals.d7.returned'));
        $this->assertEquals(50.0, $res->json('totals.d7.pct'));
        $this->assertEquals(33.3, $res->json('totals.paid_first_pct'));
    }

    #[Test]
    public function el_anticheat_de_trivia_resume_senales_y_jugadores_sospechosos() : void
    {
        $u = User::factory()->create();
        DB::table('anti_cheat_flags')->insert([
            'id' => \App\Models\Role::generateSnowflakeId(), 'user_id' => $u->id, 'game_slug' => 'trivia', 'game_id' => 'g1', 'signal_type' => 'INSTANT_RESPONSE',
            'severity' => 3, 'triggered_suspension' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('anti_cheat_flags')->insert([
            'id' => \App\Models\Role::generateSnowflakeId(), 'user_id' => $u->id, 'game_slug' => 'bingo', 'game_id' => 'g2', 'signal_type' => 'OTHER',
            'severity' => 1, 'triggered_suspension' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $q = TriviaQuestion::create(['question_text' => 'Q', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true]);
        $room = $this->room(['status' => 'playing']);
        $games = [];
        for ($g = 0; $g < 3; $g++) {
            $games[] = (string) TriviaGame::create(['room_id' => $room->id, 'game_code' => 'AC' . $g . strtoupper(substr(uniqid(), -4)), 'status' => 'finished', 'total_questions' => 1, 'time_per_question' => 15, 'player_count' => 1])->id;
        }
        $rows = [];
        for ($i = 0; $i < 21; $i++) {
            $rows[] = ['id' => TriviaGame::generateSnowflakeId(), 'game_id' => $games[$i % 3], 'player_id' => (string) $u->id, 'question_id' => $q->id . '',
                'selected_option_index' => 0, 'is_correct' => true, 'points_earned' => 100, 'response_time_ms' => 600, 'is_late' => false, 'created_at' => now(), 'updated_at' => now()];
            // la clave única exige pregunta distinta por partida
            $rows[$i]['question_id'] = TriviaQuestion::create(['question_text' => "Q{$i}", 'options' => ['A', 'B'], 'correct_option_index' => 0, 'is_active' => true])->id;
        }
        DB::connection('pgsql_trivia')->table('trivia_answers')->insert($rows);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/anticheat')->assertOk();
        $this->assertSame(1, $res->json('flags.total'));
        $this->assertSame('INSTANT_RESPONSE', $res->json('flags.by_signal.0.signal'));
        $this->assertSame($u->username, $res->json('fast_accurate_players.0.username'));
        $this->assertEquals(100.0, $res->json('fast_accurate_players.0.correct_pct'));
    }

    #[Test]
    public function la_dificultad_real_contrasta_con_la_declarada() : void
    {
        $q = TriviaQuestion::create(['question_text' => 'Dice ser difícil', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true, 'category' => 'Ciencia', 'difficulty' => 'hard']);
        $this->answers((string) $q->id, 40, 0, true);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/difficulty')->assertOk();
        $this->assertSame(1, $res->json('mismatch_count'));
        $this->assertSame('hard', $res->json('mismatches.0.declared'));
        $this->assertSame('easy', $res->json('mismatches.0.real'));
        $this->assertSame('Ciencia', $res->json('matrix.0.category'));
    }


    #[Test]
    public function la_latencia_agrupa_por_dispositivo_y_red_con_porcentaje_de_tardias() : void
    {
        $q = TriviaQuestion::create(['question_text' => 'Q', 'options' => ['A', 'B'], 'correct_option_index' => 0, 'is_active' => true]);
        $room = $this->room(['status' => 'playing']);
        $mkGame = fn (int $i) => (string) TriviaGame::create(['room_id' => $room->id, 'game_code' => 'LT' . $i . strtoupper(substr(uniqid(), -4)), 'status' => 'finished', 'total_questions' => 1, 'time_per_question' => 15, 'player_count' => 1])->id;
        $rows = [];
        foreach ([['mobile', '3g', 800, true], ['mobile', '3g', 600, false], ['desktop', '4g', 40, false], ['desktop', null, 60, false]] as $i => [$device, $net, $delay, $late]) {
            $rows[] = [
                'id' => TriviaGame::generateSnowflakeId(), 'game_id' => $mkGame($i), 'player_id' => 'P' . $i, 'question_id' => $q->id,
                'selected_option_index' => $late ? -1 : 0, 'is_correct' => ! $late, 'points_earned' => 0, 'response_time_ms' => 2000, 'is_late' => $late,
                'device' => $device, 'network_type' => $net, 'client_response_ms' => 1800, 'net_delay_ms' => $delay, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::connection('pgsql_trivia')->table('trivia_answers')->insert($rows);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/latency')->assertOk();
        $this->assertSame(4, $res->json('answers'));
        $this->assertEquals(75.0, $res->json('network_known_pct'));
        $devices = collect($res->json('by_device'))->keyBy('key');
        $this->assertEquals(50.0, $devices['mobile']['late_pct']);
        $this->assertSame(700, $devices['mobile']['avg_delay_ms']);
        $this->assertEquals(0.0, $devices['desktop']['late_pct']);
        $nets = collect($res->json('by_network'))->keyBy('key');
        $this->assertTrue(isset($nets['3g'], $nets['4g'], $nets['desconocido']));
        $this->assertSame(1, collect($res->json('by_delay'))->firstWhere('bucket', '300-1000')['answers'] - 1);
    }

    #[Test]
    public function las_horas_pico_cuentan_inscripciones_por_hora_y_dia() : void
    {
        $room = $this->room();
        $at = now()->startOfWeek()->setTime(20, 15);   // lunes 20:15 (Carbon: la semana empieza en lunes)
        foreach (['1', '2', '3'] as $uid) {
            $p = TriviaParticipant::create(['room_id' => $room->id, 'user_id' => $uid, 'status' => 'confirmed']);
            DB::connection('pgsql_trivia')->table('trivia_participants')->where('id', $p->id)->update(['created_at' => $at]);
        }
        TriviaGame::create(['room_id' => $room->id, 'game_code' => 'PK' . strtoupper(substr(uniqid(), -4)), 'status' => 'finished', 'total_questions' => 1,
            'time_per_question' => 15, 'player_count' => 3, 'started_at' => $at]);

        $res = $this->actingAs($this->admin())->getJson('/trivia/metrics/peak-hours?from=' . now()->subDays(14)->toDateString())->assertOk();
        $this->assertSame(20, $res->json('peak_hour'));
        $this->assertSame(3, $res->json('by_hour.20.registrations'));
        $this->assertSame(1, $res->json('by_hour.20.games'));
        $this->assertSame(3, $res->json('by_hour.20.players'));
        $this->assertSame('Lunes', $res->json('by_weekday.1.label'));
        $this->assertSame(3, $res->json('by_weekday.1.registrations'));
        $this->assertSame(3, $res->json('heatmap.1.20'));
    }

    #[Test]
    public function los_jugadores_no_acceden_a_las_metricas_de_gestion() : void
    {
        $player = User::factory()->create();
        foreach (['questions', 'funnel', 'economy', 'disputes', 'powerups', 'retention', 'anticheat', 'difficulty', 'latency', 'peak-hours'] as $ep) {
            $this->actingAs($player)->getJson("/trivia/metrics/{$ep}")->assertStatus(403);
        }
    }
}
