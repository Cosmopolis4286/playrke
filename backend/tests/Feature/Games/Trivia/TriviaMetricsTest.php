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
    public function los_jugadores_no_acceden_a_las_metricas_de_gestion() : void
    {
        $player = User::factory()->create();
        foreach (['questions', 'funnel', 'economy', 'disputes'] as $ep) {
            $this->actingAs($player)->getJson("/trivia/metrics/{$ep}")->assertStatus(403);
        }
    }
}
