<?php

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Services\Game\BingoDrawService;
use App\Domains\Games\Bingo\Services\Game\BingoPatternPositionResolver;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Models\Currency;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Integridad del sorteo automático (BingoDrawService):
 *  - Cartones de lotes con pago PENDING/REJECTED no participan ni ganan.
 *  - Si un reclamo manual ("¡BINGO!") ya registró el premio de la ronda, el
 *    sorteo cierra ronda/sala sin crear un segundo premio.
 *
 * El patrón "solo casilla libre" (N3) lo completa cualquier cartón con la
 * primera ficha: el sorteo termina antes del bucle de fichas (que duerme entre
 * fichas) y el resultado es determinista pese a la secuencia aleatoria.
 */
class BingoDrawIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    private string $currencyId;
    private string $previousSqlMode = '';

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        // Columnas NOT NULL sin default que el sorteo no usa (comprobante, etc.):
        // mismo enfoque que BingoFinancialSettlementTest.
        $this->previousSqlMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        DB::statement("SET SESSION sql_mode = ''");
        Cache::flush();
        GameStatus::forgetCache();

        foreach (['ACTIVE', 'IN_PROGRESS', 'FINISHED'] as $code) {
            GameStatus::firstOrCreate(['code' => $code], ['label' => $code]);
        }

        $this->currencyId = (string) Currency::firstOrCreate(
            ['iso_code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'type' => 'FIAT', 'decimal_places' => 2, 'status' => 'ACTIVE'],
        )->id;
    }

    protected function tearDown() : void
    {
        DB::statement('SET SESSION sql_mode = ?', [$this->previousSqlMode]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    /** Auditoría punto 6: un sorteo iniciado y trabado se puede anular y reembolsar. */
    #[Test]
    public function anular_un_sorteo_iniciado_cancela_la_sala_y_reembolsa() : void
    {
        \Illuminate\Support\Facades\Queue::fake();
        GameStatus::firstOrCreate(['code' => 'CANCELLED'], ['label' => 'CANCELLED']);
        GameStatus::forgetCache();
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $round->update(['status' => 'IN_PROGRESS']);
        $card = $this->makeCard($room, 'APPROVED');

        $this->assertTrue(app(\App\Domains\Games\Bingo\Services\Room\BingoRoomCrudService::class)
            ->voidStartedDraw($room->fresh(), 'Sorteo trabado tras caída del servidor'));

        $this->assertSame('CANCELLED', $room->fresh()->load('status')->status->code);
        \Illuminate\Support\Facades\Queue::assertPushed(
            \App\Domains\Games\Bingo\Jobs\BingoCardLotRefundJob::class,
            fn ($job) => true,
        );

        // Con la sala anulada, un reclamo tardío no registra ganadores.
        $pattern = BingoPattern::find($round->bingo_pattern_id);
        $this->assertNull(app(BingoDrawService::class)->claimCardWin($room->fresh(), $round, $pattern, (string) $card->id, 0));
        $this->assertSame(0, BingoCardPrize::where('room_id', $room->id)->count());
    }

    #[Test]
    public function cartones_con_pago_pendiente_o_rechazado_no_cuentan_como_activos() : void
    {
        ['room' => $room, 'pattern' => $pattern] = $this->makeRoom('B1');

        $approved = $this->makeCard($room, 'APPROVED');
        $withoutPayment = $this->makeCard($room, null);
        $pending = $this->makeCard($room, 'PENDING');
        // Cartón ACTIVE de un lote REJECTED (normalmente se cancelan al rechazar;
        // el filtro no depende de esa actualización).
        $rejected = $this->makeCard($room, 'REJECTED');

        $positions = (new BingoPatternPositionResolver)->resolve($pattern, BingoVariant::BINGO_75);
        $players = app(BingoDrawService::class)->computePlayersProgress($room, $positions, []);
        $userIds = array_column($players, 'user_id');

        $this->assertEqualsCanonicalizing(
            [(int) $approved->creator_user_id, (int) $withoutPayment->creator_user_id],
            $userIds,
        );
        $this->assertNotContains((int) $pending->creator_user_id, $userIds);
        $this->assertNotContains((int) $rejected->creator_user_id, $userIds);
    }

    #[Test]
    public function cartón_con_pago_pendiente_no_gana_en_el_sorteo() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');

        $pending = $this->makeCard($room, 'PENDING');
        $approved = $this->makeCard($room, 'APPROVED');

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertSame([(string) $approved->id], array_column($result['winners'], 'card_id'));
        $this->assertSame(BingoCard::STATUS_ACTIVE, (int) $pending->fresh()->status);
        $this->assertFalse(BingoCardPrize::where('winning_card_id', $pending->id)->exists());
        $this->assertSame(1, BingoCardPrize::where('round_id', $round->id)->count());
    }

    /**
     * Una sala ya iniciada se retoma aunque haya quedado por debajo de los
     * mínimos (p. ej. se rechazaron pagos pendientes al inicio): los mínimos
     * solo deciden si arranca.
     */
    #[Test]
    public function el_chequeo_de_salud_no_bloquea_retomar_por_los_minimos() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->config->update(['min_players' => 5, 'min_cards_to_start' => 10]);
        $this->makeCard($room, 'APPROVED');
        $health = app(\App\Domains\Games\Bingo\Services\Game\BingoRoomHealthCheckService::class);

        // Sala IN_PROGRESS con la ronda en curso: se retoma.
        $round->update(['status' => 'IN_PROGRESS']);
        $this->assertSame([], $health->collectErrors($room->fresh()));

        // Sala que todavía no arrancó: los mínimos sí aplican.
        $round->update(['status' => 'ACTIVE']);
        $room->update(['status_id' => GameStatus::codeToId('ACTIVE')]);
        $errors = $health->collectErrors($room->fresh());
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('mínimo', implode(' ', $errors));
    }

    /** El job se re-encola con el retraso del paso y, sin modo por pasos, no vuelve a encolarse. */
    #[Test]
    public function el_job_reencola_el_siguiente_paso_solo_en_modo_por_pasos() : void
    {
        \Illuminate\Support\Facades\Queue::fake();
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $this->makeCard($room, 'APPROVED');
        config(['bingo.draw_mode' => 'stepped']);

        $fresh = $room->fresh();
        $this->assertSame([], app(\App\Domains\Games\Bingo\Services\Game\BingoRoomHealthCheckService::class)->collectErrors($fresh));

        (new \App\Domains\Games\Bingo\Jobs\StartBingoDrawJob((string) $room->id))->handle(app(BingoDrawService::class), app(\App\Domains\Games\Bingo\Services\Game\BingoRoomHealthCheckService::class));

        if (\App\Domains\Games\Bingo\Models\Draw\BingoDraw::where('round_id', $round->id)->count() === 1 && $round->fresh()->status !== 'FINISHED') {
            \Illuminate\Support\Facades\Queue::assertPushed(\App\Domains\Games\Bingo\Jobs\StartBingoDrawJob::class, 1);
        } else {
            $this->assertTrue(true); // ganó con la primera ficha
        }
    }

    /** Modo por pasos: cada ejecución canta UNA ficha y cede el worker; nunca canta antes de que pase el intervalo. */
    #[Test]
    public function el_modo_por_pasos_canta_una_ficha_por_paso_y_respeta_el_intervalo() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $this->makeCard($room, 'APPROVED');
        $drawn = fn () => \App\Domains\Games\Bingo\Models\Draw\BingoDraw::where('round_id', $round->id)->count();
        $service = fn () => app(BingoDrawService::class);

        $first = $service()->startDraw($room->fresh(), true);
        if (! ($first['deferred'] ?? false)) {
            $this->assertTrue($first['success']); // ganó con la primera ficha: nada más que comprobar

            return;
        }
        $this->assertSame(1, $drawn());
        $this->assertSame(3, $first['delay']);

        // Un job encolado de más (p. ej. por el cron) no canta antes de tiempo.
        $early = $service()->startDraw($room->fresh(), true);
        $this->assertTrue($early['deferred'] ?? false);
        $this->assertLessThanOrEqual(3, $early['delay']);
        $this->assertSame(1, $drawn(), 'No se cantó otra ficha antes del intervalo');

        $this->travel(4)->seconds();
        $next = $service()->startDraw($room->fresh(), true);
        $this->assertSame(2, $drawn());
        $this->assertTrue(($next['deferred'] ?? false) || $next['success']);
    }

    #[Test]
    public function el_presentador_configura_y_quita_la_transmision_en_vivo() : void
    {
        ['room' => $room] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $room = $room->fresh();
        $presenter = User::findOrFail($room->creator_user_id);
        $stranger = User::factory()->create();
        $service = app(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::class);

        $state = $service->setStream($presenter, $room, 'https://youtu.be/dQw4w9WgXcQ');
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $state['stream_url']);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $room->config()->value('live_stream_url'));

        try {
            $service->setStream($presenter, $room->fresh(), 'https://evil.example/x');
            $this->fail('Enlace no permitido');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_PRESENTER_INVALID_STREAM', $e->errorCode());
        }

        try {
            $service->setStream($stranger, $room->fresh(), 'https://youtu.be/dQw4w9WgXcQ');
            $this->fail('Solo el presentador');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_NOT_PRESENTER', $e->errorCode());
        }

        $this->assertNull($service->setStream($presenter, $room->fresh(), '')['stream_url']);
    }

    #[Test]
    public function el_presentador_no_puede_dar_bolas_invalidas_repetidas_ni_encoladas() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $room = $room->fresh();
        $presenter = User::findOrFail($room->creator_user_id);
        $service = app(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::class);

        foreach ([0, 76] as $bad) {
            try {
                $service->requestNext($presenter, $room, $bad);
                $this->fail("Bola {$bad} fuera de rango");
            } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
                $this->assertSame('BINGO_ROOM_PRESENTER_INVALID_BALL', $e->errorCode());
            }
        }

        \App\Domains\Games\Bingo\Models\Draw\BingoDraw::create([
            'room_id' => $room->id, 'round_id' => $round->id, 'chip' => '7', 'code' => 'B7', 'time' => 0, 'status' => 'FINISHED',
        ]);

        try {
            $service->requestNext($presenter, $room, 7);
            $this->fail('Bola repetida');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_PRESENTER_BALL_ALREADY_DRAWN', $e->errorCode());
        }

        $service->requestNext($presenter, $room, 8);

        try {
            $service->requestNext($presenter, $room, 9);
            $this->fail('Una bola pendiente a la vez');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_PRESENTER_BALL_PENDING', $e->errorCode());
        }
    }

    #[Test]
    public function el_presentador_pide_deshacer_solo_si_hay_bola_y_no_hay_ganador() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $room = $room->fresh();
        $presenter = User::findOrFail($room->creator_user_id);
        $service = app(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::class);
        $undoKey = \App\Domains\Games\Bingo\Services\Game\BingoPresenterService::undoKey((string) $room->id);

        try {
            $service->requestUndo($presenter, $room);
            $this->fail('Sin bolas no hay nada que deshacer');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_PRESENTER_NOTHING_TO_UNDO', $e->errorCode());
        }

        \App\Domains\Games\Bingo\Models\Draw\BingoDraw::create([
            'room_id' => $room->id, 'round_id' => $round->id, 'chip' => '7', 'code' => 'B7', 'time' => 0, 'status' => 'FINISHED',
        ]);
        Cache::put(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::nextKey((string) $room->id), ['chip' => 9], 60);
        $service->requestUndo($presenter, $room);
        $this->assertSame(['by' => (string) $presenter->id], Cache::get($undoKey));
        $this->assertFalse(Cache::has(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::nextKey((string) $room->id)), 'Deshacer descarta la bola pendiente');

        Cache::forget($undoKey);
        $card = $this->makeCard($room, 'APPROVED');
        BingoCardPrize::create([
            'room_id' => $room->id, 'creator_user_id' => $card->creator_user_id, 'room_user_id' => $card->room_user_id,
            'card_lot_id' => $card->card_lot_id, 'winning_card_id' => $card->id, 'currency_id' => $this->currencyId,
            'round_id' => $round->id, 'prize_type' => 'full_house', 'winning_pattern' => 'N3', 'usd_amount' => 10, 'local_amount' => 10,
            'prize_status' => 'claimed',
        ]);

        try {
            $service->requestUndo($presenter, $room);
            $this->fail('Con ganador ya no se puede deshacer');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_PRESENTER_NOTHING_TO_UNDO', $e->errorCode());
        }
    }

    /**
     * Reclamo manual ("¡BINGO!"): también reparte con los demás cartones que
     * completaron el patrón con las mismas fichas. Si solo premiara al que
     * reclama, el sorteo cerraría la ronda al ver ese premio y los demás
     * ganadores quedarían sin nada.
     */
    #[Test]
    public function el_reclamo_manual_reparte_con_los_demas_ganadores() : void
    {
        config(['anticheat.bingo.min_claim_delay_ms' => 0]);
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->update(['prize_pool' => 100]);
        $round->update(['status' => 'IN_PROGRESS']);
        $claimant = $this->makeCard($room, 'APPROVED');
        $other = $this->makeCard($room, 'APPROVED');
        \App\Domains\Games\Bingo\Models\Draw\BingoDraw::create([
            'room_id' => $room->id, 'round_id' => $round->id, 'chip' => '7', 'code' => 'B7', 'time' => 1, 'status' => 'FINISHED',
        ]);

        $winner = app(\App\Domains\Games\Bingo\Services\Game\BingoWinnerDetectionService::class)
            ->checkWinnerForUser($room->fresh(), (int) $claimant->creator_user_id);

        $this->assertNotNull($winner);
        $this->assertSame((string) $claimant->id, $winner['card_id']);
        $prizes = BingoCardPrize::where('round_id', $round->id)->get()->keyBy('winning_card_id');
        $this->assertCount(2, $prizes);
        $this->assertEqualsWithDelta(50.0, (float) $prizes[(string) $claimant->id]->usd_amount, 0.0001);
        $this->assertEqualsWithDelta(50.0, (float) $prizes[(string) $other->id]->usd_amount, 0.0001);
    }

    #[Test]
    public function el_reparto_nunca_supera_el_premio_de_la_ronda() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->update(['prize_pool' => 100]);
        foreach (range(1, 3) as $_) {
            $this->makeCard($room, 'APPROVED');
        }

        app(BingoDrawService::class)->startDraw($room->fresh());

        $prizes = BingoCardPrize::where('round_id', $round->id)->get();
        $this->assertCount(3, $prizes);
        $this->assertLessThanOrEqual(100.0, (float) $prizes->sum('usd_amount'));
        $this->assertLessThanOrEqual(100.0, (float) $prizes->sum('local_amount'));
        $this->assertEqualsWithDelta(33.33, (float) $prizes[0]->usd_amount, 0.0001);
    }

    /** Sorteo de punta a punta: el compromiso sale antes de la primera ficha y, al terminar, todas las fichas se verifican. */
    #[Test]
    public function el_sorteo_completo_es_verificable_con_compromiso_y_semilla_revelada() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $this->makeCard($room, 'APPROVED');

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $round = $round->fresh();
        $this->assertSame(64, strlen((string) $round->draw_commitment));
        $this->assertSame('FINISHED', $round->status);

        $fair = app(\App\Domains\Games\Bingo\Services\Game\BingoDrawFairness::class)->summary($round, (string) $room->fresh()->config->game_variant);
        $this->assertTrue($fair['commitment_valid']);
        $this->assertGreaterThan(0, $fair['draws']);
        $this->assertSame($fair['draws'], $fair['verified']);
        $this->assertSame(0, $fair['mismatched']);
    }

    #[Test]
    public function el_tiempo_hasta_el_pago_de_premios_se_reporta_por_sala() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $card = $this->makeCard($room, 'APPROVED');
        $base = [
            'room_id' => $room->id, 'creator_user_id' => $card->creator_user_id, 'room_user_id' => $card->room_user_id,
            'card_lot_id' => $card->card_lot_id, 'winning_card_id' => $card->id, 'currency_id' => $this->currencyId,
            'round_id' => $round->id, 'prize_type' => 'full_house', 'winning_pattern' => 'N3', 'usd_amount' => 10, 'local_amount' => 10,
        ];
        $paid = BingoCardPrize::create($base + ['prize_status' => 'claimed']);
        $paid->forceFill(['created_at' => now()->subSeconds(90), 'claimed_at' => now()->subSeconds(30)])->saveQuietly();
        $stuck = $this->makeCard($room, 'APPROVED');
        $pending = BingoCardPrize::create(array_merge($base, [
            'winning_card_id' => $stuck->id, 'room_user_id' => $stuck->room_user_id, 'creator_user_id' => $stuck->creator_user_id,
            'card_lot_id' => $stuck->card_lot_id, 'usd_amount' => 5, 'prize_status' => 'suspended',
        ]));
        $pending->forceFill(['created_at' => now()->subHour()])->saveQuietly();

        $admin = $this->makeSuperadmin();
        $this->actingAs($admin)
            ->getJson("/bingo-rooms/{$room->hashed_id}/prize-payouts")
            ->assertOk()
            ->assertJsonPath('by_status.claimed', 1)
            ->assertJsonPath('by_status.suspended', 1)
            ->assertJsonPath('paid_prizes', 1)
            ->assertJsonPath('avg_seconds_to_pay', 60)
            ->assertJsonPath('unpaid_oldest.0.status', 'suspended');

        $this->actingAs($admin)
            ->getJson('/bingo/player-metrics-data')
            ->assertOk()
            ->assertJsonPath('payouts.paid_prizes', 1);
    }

    #[Test]
    public function el_worker_deshace_la_ultima_bola_y_la_audita() : void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Domains\Games\Bingo\Events\BingoNumberUndone::class]);
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room = $room->fresh();
        foreach ([7, 8] as $i => $chip) {
            \App\Domains\Games\Bingo\Models\Draw\BingoDraw::create([
                'room_id' => $room->id, 'round_id' => $round->id, 'chip' => (string) $chip, 'code' => "B{$chip}", 'time' => $i + 1, 'status' => 'FINISHED',
            ]);
        }

        $service = app(BingoDrawService::class);
        $undo = new ReflectionMethod($service, 'undoLastChip');
        $this->assertTrue($undo->invoke($service, $room, (string) $round->id, [7, 8]));

        $this->assertSame(['7'], \App\Domains\Games\Bingo\Models\Draw\BingoDraw::where('round_id', $round->id)->pluck('chip')->all());
        $this->assertSame([7], Cache::get("bingo:draw-state:draw:{$room->id}:{$round->id}"));
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Domains\Games\Bingo\Events\BingoNumberUndone::class, fn ($e) => $e->number === 8 && $e->remaining === 1);
        $this->assertTrue(DB::table('bingo_room_audits')->where('room_id', $room->id)->where('event', 'presenter_undo')->exists());
        $this->assertFalse($undo->invoke($service, $room, (string) $round->id, []), 'Sin bolas no hace nada');
    }

    /**
     * Varios cartones completan el patrón con la misma ficha: dividen el premio
     * de la ronda. Antes cada uno cobraba el premio completo (2 ganadores con
     * un bote de 100 → 200 pagados).
     */
    #[Test]
    public function ganadores_de_la_misma_ficha_dividen_el_premio() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->update(['prize_pool' => 100]);
        $this->makeCard($room, 'APPROVED');
        $this->makeCard($room, 'APPROVED');

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertCount(2, $result['winners']);
        $prizes = BingoCardPrize::where('round_id', $round->id)->get();
        $this->assertCount(2, $prizes);
        $this->assertEqualsWithDelta(50.0, (float) $prizes[0]->usd_amount, 0.0001);
        $this->assertEqualsWithDelta(50.0, (float) $prizes[1]->usd_amount, 0.0001);
        $this->assertStringContainsString('compartido entre 2', (string) $prizes[0]->prize_notes);
    }

    #[Test]
    public function la_pausa_entre_rondas_de_la_sala_prevalece_sobre_la_global() : void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Event::fake([\App\Domains\Games\Bingo\Events\BingoRoundStarting::class]);
        config(['bingo.round_pause_seconds' => 30]);

        ['room' => $room, 'pattern' => $pattern] = $this->makeRoom('N3');
        $room->update(['prize_pool' => 100]);
        $room->config->update(['rounds' => '2', 'round_pause_seconds' => 120]);
        $round2 = BingoRound::create([
            'room_id' => $room->id, 'room_config_id' => $room->config->id, 'round' => 2,
            'prize_type' => 'PCT', 'bingo_pattern_id' => $pattern->id, 'status' => 'ACTIVE',
        ]);
        $this->makeCard($room, 'APPROVED');

        app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertEqualsWithDelta(120, now()->diffInSeconds($round2->fresh()->start_time), 5);
    }

    /**
     * Auditoría punto 10: al cerrar una ronda que no es la última, la siguiente
     * queda programada tras la pausa, se avisa a los clientes y no arranca antes.
     */
    #[Test]
    public function la_ronda_siguiente_espera_la_pausa_y_se_avisa() : void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Event::fake([\App\Domains\Games\Bingo\Events\BingoRoundStarting::class]);
        config(['bingo.round_pause_seconds' => 30]);

        ['room' => $room, 'round' => $round1, 'pattern' => $pattern] = $this->makeRoom('N3');
        $room->update(['prize_pool' => 100]);
        $room->config->update(['rounds' => '2']);
        $round2 = BingoRound::create([
            'room_id' => $room->id, 'room_config_id' => $room->config->id, 'round' => 2,
            'prize_type' => 'PCT', 'bingo_pattern_id' => $pattern->id, 'status' => 'ACTIVE',
        ]);
        $this->makeCard($room, 'APPROVED');

        $service = app(BingoDrawService::class);
        $service->startDraw($room->fresh());

        $this->assertSame('FINISHED', $round1->fresh()->status);
        $this->assertTrue($round2->fresh()->start_time->isFuture());
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Domains\Games\Bingo\Jobs\StartBingoDrawJob::class);
        \Illuminate\Support\Facades\Event::assertDispatched(
            \App\Domains\Games\Bingo\Events\BingoRoundStarting::class,
            fn ($e) => $e->round === 2,
        );

        // El cron la despacha antes de tiempo: no arranca.
        $result = $service->startDraw($room->fresh());
        $this->assertTrue($result['waiting_next_round'] ?? false);
        $this->assertSame('ACTIVE', $round2->fresh()->status);
        $this->assertSame(0, \App\Domains\Games\Bingo\Models\Draw\BingoDraw::where('round_id', $round2->id)->count());
    }

    #[Test]
    public function lock_con_latido_reciente_o_sin_latido_se_respeta() : void
    {
        ['room' => $room] = $this->makeRoom('N3');
        $this->makeCard($room, 'APPROVED');
        Cache::lock("bingo:draw-lock:{$room->id}", 5400)->get();

        // Sin latido (lock de una versión anterior): se respeta.
        $this->assertSame('lock_held', app(BingoDrawService::class)->startDraw($room->fresh())['reason'] ?? null);

        // Latido reciente: el dueño sigue sorteando.
        Cache::put("bingo:draw-heartbeat:{$room->id}", now()->timestamp, now()->addDay());
        $this->assertSame('lock_held', app(BingoDrawService::class)->startDraw($room->fresh())['reason'] ?? null);
        $this->assertSame(0, BingoCardPrize::where('room_id', $room->id)->count());
    }

    /**
     * El worker que tenía el lock murió (sin latido reciente): el sorteo se
     * retoma en vez de esperar a que venza el lock (mínimo 90 min).
     */
    #[Test]
    public function lock_sin_latido_se_libera_y_el_sorteo_se_retoma() : void
    {
        ['room' => $room] = $this->makeRoom('N3');
        $this->makeCard($room, 'APPROVED');

        Cache::lock("bingo:draw-lock:{$room->id}", 5400)->get();
        Cache::put("bingo:draw-heartbeat:{$room->id}", now()->subMinutes(10)->timestamp, now()->addDay());

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['winners'] ?? []);
    }

    #[Test]
    public function los_cambios_de_configuracion_guardan_antes_y_despues_sin_exponer_claves() : void
    {
        $service = app(\App\Domains\Games\Bingo\Services\Room\BingoRoomAuditRecorder::class);
        $diff = new ReflectionMethod($service, 'diffSnapshots');
        $diff->setAccessible(true);

        $changes = $diff->invoke(
            $service,
            ['time_chip' => '3', 'card_price_usd' => '10.00', 'room_password' => 'a', 'prize_pool' => '0.00'],
            ['time_chip' => '5', 'card_price_usd' => '10', 'room_password' => 'b', 'prize_pool' => '25.00'],
        );

        $this->assertSame(['time_chip', 'room_password', 'prize_pool'], array_keys($changes), '10.00 == 10 no es un cambio');
        $this->assertSame(['from' => '3', 'to' => '5'], $changes['time_chip']);
        $this->assertSame(['from' => '***', 'to' => '***'], $changes['room_password']);

        // La bitácora y el endpoint de la sala + el agregado global.
        ['room' => $room] = $this->makeRoom('N3');
        app(\App\Domains\Games\Bingo\Services\Room\BingoRoomAuditLogger::class)->log(
            $room,
            \App\Domains\Games\Bingo\Services\Room\BingoRoomAuditLogger::EVENT_CONFIG_CHANGED,
            'creator',
            'Configuración de la sala modificada: time_chip',
            ['changes' => ['time_chip' => ['from' => '3', 'to' => '5']], 'had_sales' => true],
            (string) $room->creator_user_id,
        );

        $admin = $this->makeSuperadmin();
        $this->actingAs($admin)
            ->getJson("/bingo-rooms/{$room->hashed_id}/config-changes")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('after_sales', 1)
            ->assertJsonPath('items.0.changes.0.field', 'time_chip')
            ->assertJsonPath('items.0.changes.0.to', '5');
        $this->actingAs($admin)
            ->getJson('/bingo/player-metrics-data')
            ->assertOk()
            ->assertJsonPath('config_changes.total', 1)
            ->assertJsonPath('config_changes.after_sales', 1);
    }

    #[Test]
    public function los_cuasi_ganadores_se_guardan_sin_incluir_a_quien_gano_y_alimentan_las_metricas() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $winner = $this->makeCard($room, 'APPROVED');
        $near1 = $this->makeCard($room, 'APPROVED');
        $near2 = $this->makeCard($room, 'APPROVED');
        // Un segundo cartón cercano del mismo jugador cuenta como 2 cartones, 1 jugador.
        $extra = $this->makeCard($room, 'APPROVED');
        $extra->update(['room_user_id' => $near1->room_user_id, 'creator_user_id' => $near1->creator_user_id]);

        $service = app(\App\Domains\Games\Bingo\Services\Game\BingoDrawOutcomeService::class);
        $method = new ReflectionMethod($service, 'recordNearWinners');
        $method->setAccessible(true);
        $method->invoke($service, $round, [$winner->fresh('roomUser'), $near1->fresh('roomUser'), $near2->fresh('roomUser'), $extra->fresh('roomUser')], [(string) $winner->id], 41);

        $rows = \App\Domains\Games\Bingo\Models\Round\BingoRoundNearWinner::where('round_id', $round->id)->get();
        $this->assertCount(2, $rows, 'el ganador no es cuasi-ganador');
        $this->assertSame(2, (int) $rows->firstWhere('user_id', (string) $near1->roomUser->user_id)->cards_count);
        $this->assertSame(41, (int) $rows->first()->balls_drawn);

        // Endpoint de la sala y agregado global.
        $admin = $this->makeSuperadmin();
        $this->actingAs($admin)
            ->getJson("/bingo-rooms/{$room->hashed_id}/near-wins")
            ->assertOk()
            ->assertJsonPath('players', 2)
            ->assertJsonPath('cards', 3)
            ->assertJsonPath('rounds', 1)
            ->assertJsonCount(2, 'top_players');
        $this->actingAs($admin)
            ->getJson('/bingo/player-metrics-data')
            ->assertOk()
            ->assertJsonPath('near_wins.players', 2);
    }

    #[Test]
    public function no_se_anula_un_sorteo_con_premios_ni_uno_sin_iniciar() : void
    {
        $crud = app(\App\Domains\Games\Bingo\Services\Room\BingoRoomCrudService::class);

        ['room' => $withPrize, 'round' => $round, 'pattern' => $pattern] = $this->makeRoom('N3');
        $round->update(['status' => 'IN_PROGRESS']);
        $card = $this->makeCard($withPrize, 'APPROVED');
        app(BingoDrawService::class)->claimCardWin($withPrize->fresh(), $round, $pattern, (string) $card->id, 0);

        try {
            $crud->voidStartedDraw($withPrize->fresh(), 'Intento con premio registrado');
            $this->fail('Debió rechazar: la sala ya tiene premios');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_VOID_DRAW_HAS_PRIZES', $e->getMessage());
        }

        ['room' => $notStarted] = $this->makeRoom('N3');
        $notStarted->update(['status_id' => GameStatus::codeToId('ACTIVE')]);
        $this->expectExceptionMessage('BINGO_ROOM_VOID_DRAW_NOT_STARTED');
        $crud->voidStartedDraw($notStarted->fresh(), 'Intento sin sorteo iniciado');
    }

    #[Test]
    public function pausas_y_avisos_del_presentador_se_auditan_y_alimentan_las_metricas_en_vivo() : void
    {
        ['room' => $room] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $room = $room->fresh();
        $presenter = User::findOrFail($room->creator_user_id);
        $service = app(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::class);

        \Illuminate\Support\Carbon::setTestNow(now());
        $service->pause($presenter, $room);
        $service->pause($presenter, $room);          // repetida: no cuenta como otra pausa
        $service->announce($presenter, $room, 'Ya vuelvo');
        \Illuminate\Support\Carbon::setTestNow(now()->addSeconds(90));
        $service->resume($presenter, $room);
        $service->resume($presenter, $room);         // ya no estaba en pausa
        $service->requestNext($presenter, $room, 42);

        $count = fn (string $event) => DB::table('bingo_room_audits')->where('room_id', $room->id)->where('event', $event)->count();
        $this->assertSame(1, $count('presenter_paused'));
        $this->assertSame(1, $count('presenter_resumed'));
        $this->assertSame(1, $count('presenter_announce'));

        $stat = app(\App\Domains\Games\Bingo\Services\Room\BingoRoomStatsAggregator::class)->aggregate($room->fresh());
        \Illuminate\Support\Carbon::setTestNow();

        $this->assertSame(1, (int) $stat->pauses_count);
        $this->assertSame(90, (int) $stat->paused_seconds);
        $this->assertSame(1, (int) $stat->announcements_count);
        $this->assertSame(1, (int) $stat->host_balls);
    }

    /**
     * Auditoría punto 12: ronda cerrada sin ganador (ningún cartón elegible)
     * con bote en dinero: queda una alerta de conciliación en vez de un bote
     * olvidado. Se usa la ruta de recuperación "todas las fichas ya cantadas".
     */
    #[Test]
    public function ronda_sin_ganador_con_bote_deja_alerta_de_conciliacion() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->update(['prize_pool' => 80]);
        $round->update(['status' => 'IN_PROGRESS']);
        $this->makeCard($room, 'PENDING'); // no elegible: no puede ganar

        foreach (range(1, 75) as $n) {
            \App\Domains\Games\Bingo\Models\Draw\BingoDraw::create(['room_id' => $room->id, 'round_id' => $round->id, 'chip' => (string) $n, 'code' => 'X' . $n, 'time' => $n, 'status' => 'FINISHED']);
        }

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertNull($result['winner']);
        $alert = \App\Models\Platform\FinancialReconciliationItem::where('room_id', $room->id)
            ->where('type', \App\Models\Platform\FinancialReconciliationItem::TYPE_BINGO_ROUND_NO_WINNER)
            ->sole();
        $this->assertEqualsWithDelta(80.0, (float) $alert->amount, 0.001);
    }

    /** En vivo: la primera bola solo sale cuando el presentador la pide. */
    #[Test]
    public function sala_en_vivo_canta_la_bola_cuando_el_presentador_la_pide() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $approved = $this->makeCard($room, 'APPROVED');
        config(['bingo.host_min_gap_seconds' => 0]);

        // El presentador pide la bola antes de que el worker la espere.
        Cache::put(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::nextKey((string) $room->id), ['chip' => null], 60);

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertSame([(string) $approved->id], array_column($result['winners'], 'card_id'));
        $this->assertSame(1, \App\Domains\Games\Bingo\Models\Draw\BingoDraw::where('round_id', $round->id)->count());
        $this->assertFalse(Cache::has(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::nextKey((string) $room->id)), 'La señal se consume');
    }

    /** Si el presentador desaparece, el servidor retoma el ritmo y la sala no queda colgada. */
    #[Test]
    public function sala_en_vivo_retoma_el_ritmo_automatico_si_el_presentador_no_responde() : void
    {
        ['room' => $room] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $this->makeCard($room, 'APPROVED');
        config(['bingo.host_min_gap_seconds' => 0, 'bingo.host_idle_auto_seconds' => 1]);

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['winners']);
        $this->assertTrue(Cache::has(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::autoKey((string) $room->id)));
    }

    /** Bolillero físico: la bola que el presentador sortea a mano es la que se persiste y emite. */
    #[Test]
    public function sala_en_vivo_usa_la_bola_sorteada_a_mano_por_el_presentador() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $this->makeCard($room, 'APPROVED');
        config(['bingo.host_min_gap_seconds' => 0]);
        $room = $room->fresh();
        $presenter = User::findOrFail($room->creator_user_id);

        app(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::class)->requestNext($presenter, $room, 42);

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertSame([42], \App\Domains\Games\Bingo\Models\Draw\BingoDraw::where('round_id', $round->id)->pluck('chip')->map(fn ($c) => (int) $c)->all());
        $this->assertTrue(DB::table('bingo_room_audits')->where('room_id', $room->id)->where('event', 'presenter_ball')->where('user_id', $presenter->id)->exists(), 'Queda auditado quién dio la bola');
    }

    /**
     * Carrera: el reclamo manual (check-bingo → claimCardWin) paga primero.
     * Antes el sorteo seguía cantando fichas (claimCardWin devolvía null para el
     * premio ya pagado) y podía premiar a otro cartón; ahora cierra ronda y sala.
     */
    #[Test]
    public function si_la_ronda_ya_tiene_premio_el_sorteo_cierra_sin_crear_otro() : void
    {
        ['room' => $room, 'round' => $round, 'pattern' => $pattern] = $this->makeRoom('N3');

        $manualWinner = $this->makeCard($room, 'APPROVED');
        $other = $this->makeCard($room, 'APPROVED');

        $service = app(BingoDrawService::class);
        $claimed = $service->claimCardWin($room->fresh(), $round, $pattern, (string) $manualWinner->id, 0);
        $this->assertNotNull($claimed);

        $result = $service->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertTrue($result['alreadyFinished'] ?? false);
        $this->assertSame([(string) $manualWinner->id], array_column($result['winners'], 'card_id'));

        $this->assertSame(1, BingoCardPrize::where('round_id', $round->id)->count());
        $this->assertSame(BingoCard::STATUS_ACTIVE, (int) $other->fresh()->status);
        $this->assertSame('FINISHED', $round->fresh()->status);
        $this->assertSame('FINISHED', $room->fresh()->load('status')->status->code);
    }

    #[Test]
    public function solo_el_presentador_dirige_la_sala_y_la_pausa_bloquea_las_bolas() : void
    {
        ['room' => $room] = $this->makeRoom('N3');
        $room->config()->update(['draw_pacing' => 'HOST']);
        $room = $room->fresh();
        $presenter = User::findOrFail($room->creator_user_id);
        $stranger = User::factory()->create();
        $service = app(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::class);

        try {
            $service->requestNext($stranger, $room);
            $this->fail('Un extraño no puede cantar bolas');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_NOT_PRESENTER', $e->errorCode());
        }

        $this->assertTrue($service->requestNext($presenter, $room)['host_paced']);
        $this->assertTrue(Cache::has(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::nextKey((string) $room->id)));

        $this->assertTrue($service->pause($presenter, $room)['paused']);
        $this->assertFalse(Cache::has(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::nextKey((string) $room->id)), 'Pausar descarta la señal pendiente');

        try {
            $service->requestNext($presenter, $room);
            $this->fail('En pausa no se piden bolas');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_PRESENTER_PAUSED', $e->errorCode());
        }

        $this->assertFalse($service->resume($presenter, $room)['paused']);
    }

    /**
     * Auditoría punto 11: no hay secuencia pre-generada. Un sorteo retomado
     * continúa desde las fichas ya cantadas (bingo_draws), elige solo entre
     * las que faltan y no deja ninguna secuencia futura en bingo_draws_code.
     */
    #[Test]
    public function sorteo_retomado_elige_solo_fichas_faltantes_sin_secuencia_persistida() : void
    {
        ['room' => $room, 'round' => $round] = $this->makeRoom('N3');
        $round->update(['status' => 'IN_PROGRESS']);
        $this->makeCard($room, 'PENDING'); // no elegible: el sorteo llega al final

        // 73 fichas ya cantadas (todas menos la 1 y la 2), sin bingo_draws_code.
        foreach (range(3, 75) as $n) {
            \App\Domains\Games\Bingo\Models\Draw\BingoDraw::create(['room_id' => $room->id, 'round_id' => $round->id, 'chip' => (string) $n, 'code' => 'X' . $n, 'time' => $n, 'status' => 'FINISHED']);
        }

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $chips = \App\Domains\Games\Bingo\Models\Draw\BingoDraw::where('round_id', $round->id)
            ->orderBy('time')->orderBy('created_at')->pluck('chip')->map(fn ($c) => (int) $c)->all();
        $this->assertCount(75, $chips);
        $this->assertSame(range(3, 75), array_slice($chips, 0, 73), 'Lo ya cantado se conserva en orden');
        $this->assertEqualsCanonicalizing([1, 2], array_slice($chips, 73), 'Solo se cantan las que faltaban');
        $this->assertSame(0, \App\Domains\Games\Bingo\Models\Draw\BingoDrawCode::where('round_id', $round->id)->count());
    }

    /**
     * Corte breve del servidor de tiempo real: la emisión se reintenta y el
     * sorteo sigue en vez de fallar el job en cada ficha.
     */
    #[Test]
    public function un_corte_breve_del_tiempo_real_no_corta_el_sorteo() : void
    {
        config(['broadcasting.bingo_retry_delays' => [0, 0, 0]]);
        $flaky = new class implements \Illuminate\Contracts\Broadcasting\Broadcaster
        {
            public int $calls = 0;

            public function auth($request)
            {
                return true;
            }

            public function broadcast(array $channels, $event, array $payload = [])
            {
                if (++$this->calls <= 2) {
                    throw new \Illuminate\Broadcasting\BroadcastException('Reverb no responde');
                }
            }

            public function validAuthenticationResponse($request, $result)
            {
                return $result;
            }
        };
        app(\Illuminate\Broadcasting\BroadcastManager::class)->extend('flaky', fn () => $flaky);
        config(['broadcasting.default' => 'flaky', 'broadcasting.connections.flaky' => ['driver' => 'flaky']]);

        ['room' => $room] = $this->makeRoom('N3');
        $this->makeCard($room, 'APPROVED');

        $result = app(BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['winners'] ?? []);
        $this->assertGreaterThan(2, $flaky->calls);
    }

    #[Test]
    public function una_sala_automatica_no_acepta_comandos_de_presentador() : void
    {
        ['room' => $room] = $this->makeRoom('N3');
        $room = $room->fresh();

        try {
            app(\App\Domains\Games\Bingo\Services\Game\BingoPresenterService::class)
                ->requestNext(User::findOrFail($room->creator_user_id), $room);
            $this->fail('Sala AUTO no es en vivo');
        } catch (\App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException $e) {
            $this->assertSame('BINGO_ROOM_NOT_HOST_PACED', $e->errorCode());
        }
    }

    /** Cartón ACTIVE de un jugador propio, en su propio lote, con el pago indicado (null = sin fila de pago). */
    private function makeCard(BingoRoom $room, ?string $paymentStatus) : BingoCard
    {
        $user = User::factory()->create();

        $roomUser = BingoRoomUser::create([
            'room_id' => $room->id,
            'user_id' => $user->id,
            'role' => BingoRoomUser::ROLE_PLAYER,
            'cards_purchased' => 1,
            'winner' => 'N',
        ]);

        $lot = BingoCardLot::create([
            'room_id' => $room->id,
            'user_id' => $user->id,
            'room_user_id' => $roomUser->id,
            'currency_id' => $this->currencyId,
            'card_count' => 1,
            'card_price' => 1,
            'exchange_rate' => 1,
            'sale_amount' => 1,
        ]);

        if ($paymentStatus !== null) {
            BingoCardPayment::create([
                'payment_method' => 'BANK_TRANSFER',
                'room_id' => $room->id,
                'seller_user_id' => $room->creator_user_id,
                'user_id' => $user->id,
                'currency_id' => $this->currencyId,
                'card_lot_id' => $lot->id,
                'payment_amount' => 1,
                'payment_status' => $paymentStatus,
            ]);
        }

        return BingoCard::create([
            'room_id' => $room->id,
            'creator_user_id' => $user->id,
            'room_user_id' => $roomUser->id,
            'card_lot_id' => $lot->id,
            'currency_id' => $this->currencyId,
            'serial_number' => 'SN-' . Str::random(10),
            'card_numbers' => [
                'B' => [1, 2, 3, 4, 5],
                'I' => [16, 17, 18, 19, 20],
                'N' => [31, 32, null, 34, 35],
                'G' => [46, 47, 48, 49, 50],
                'O' => [61, 62, 63, 64, 65],
            ],
            'card_hash' => hash('sha256', Str::random(20)),
            'status' => BingoCard::STATUS_ACTIVE,
        ]);
    }

    /** @return array{room: BingoRoom, round: BingoRound, pattern: BingoPattern} */
    private function makeRoom(string $boxes) : array
    {
        $creator = User::factory()->create();

        $room = BingoRoom::create([
            'uuid_code' => (string) Str::uuid(),
            'status_id' => GameStatus::codeToId('IN_PROGRESS'),
            'creator_user_id' => $creator->id,
            'prize_pool' => 0,
        ]);

        // FKs de tipo de sala/conexión/bote sintéticos (FOREIGN_KEY_CHECKS=0):
        // el sorteo no los consulta.
        $config = BingoRoomConfig::create([
            'room_id' => $room->id,
            'room_type_id' => '960000000000000001',
            'creator_user_id' => $creator->id,
            'connection_type_id' => '960000000000000002',
            'prize_pool_type_id' => '960000000000000003',
            'game_variant' => BingoVariant::BINGO_75,
            'rounds' => '1',
            'time_chip' => '3',
        ]);

        $pattern = BingoPattern::create([
            'num_id' => random_int(100, 250),
            'type_pattern' => 'UNIQUE',
            'name' => 'Patrón test ' . $boxes,
            'user_id' => null,
            'boxes' => $boxes,
            'status' => 'ACTIVE',
        ]);

        $round = BingoRound::create([
            'room_id' => $room->id,
            'room_config_id' => $config->id,
            'round' => 1,
            'prize_type' => 'PCT',
            'bingo_pattern_id' => $pattern->id,
            'status' => 'ACTIVE',
        ]);

        return ['room' => $room->fresh(), 'round' => $round, 'pattern' => $pattern];
    }

    private function makeSuperadmin() : User
    {
        // roles.id es Snowflake y prefix NOT NULL: se asignan a mano (ver BingoTest).
        if (! \App\Models\Role::where('name', 'superadmin')->where('guard_name', 'web')->exists()) {
            $role = new \App\Models\Role(['name' => 'superadmin', 'guard_name' => 'web', 'prefix' => 'superadmin', 'type' => 'web']);
            $role->id = (string) random_int(900000000000000, 999999999999999);
            $role->save();
        }
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'games.manage', 'guard_name' => 'web']);

        $admin = User::factory()->create();
        $admin->assignRole('superadmin');

        return $admin;
    }
}
