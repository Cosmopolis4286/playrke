<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Contracts\RoomServiceInterface;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\GameEngineService;
use App\Domains\Games\Trivia\Services\TriviaRoomRefundService;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\User;
use Database\Seeders\MovementTypeSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** Recuperación ante fallos: inscripción cobrada sin plaza y cierre de partida interrumpido. */
class TriviaFailureRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();
        Redis::flushall();
        Queue::fake();
    }

    public function test_a_failed_enrollment_after_the_charge_is_refunded_and_a_retry_charges_again() : void
    {
        [$room, $currency] = $this->paidRoom();
        $user = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => 100, 'bonus_balance' => 0, 'status' => 'ACTIVE']);
        $join = app(JoinRoomAction::class);

        $fail = true;
        DB::connection('pgsql_trivia')->listen(function(QueryExecuted $query) use (&$fail) {
            if ($fail && str_contains(strtolower($query->sql), 'insert into "trivia_participants"')) {
                throw new RuntimeException('fallo simulado al inscribir');
            }
        });

        try {
            $join->execute((string) $room->id, (string) $user->id, 'Jugador');
            $this->fail('La inscripción debía fallar.');
        } catch (RuntimeException $e) {
            $this->assertSame('fallo simulado al inscribir', $e->getMessage());
        }

        // Cobrado y devuelto en el acto: el saldo vuelve a 100 y no hay plaza.
        $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001);
        $this->assertSame(1, WalletMovement::where('user_id', $user->id)->where('type', WalletMovement::TYPE_REFUND)->count());
        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', (string) $room->id)->count());

        // Reintento: se cobra otra vez (no entra gratis por reutilizar el cobro ya devuelto).
        $fail = false;
        $join->execute((string) $room->id, (string) $user->id, 'Jugador');
        $this->assertEqualsWithDelta(90.0, (float) $wallet->fresh()->balance, 0.001);
        $this->assertSame(1, DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', (string) $room->id)->count());
    }

    public function test_an_interrupted_finish_leaves_the_game_open_and_can_be_retried() : void
    {
        $room = TriviaRoom::create([
            'code' => 'FR' . strtoupper(Str::random(4)), 'title' => 'Cierre', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15,
        ]);
        TriviaQuestion::create(['question_text' => 'P1', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true]);
        $player = User::factory()->create();
        app(JoinRoomAction::class)->execute((string) $room->id, (string) $player->id, 'Jugador');
        $gameId = app(StartGameAction::class)->execute((string) $room->id, null, [])->gameId;

        $boom = true;
        TriviaGame::updating(function() use (&$boom) {
            if ($boom) {
                throw new RuntimeException('fallo simulado al cerrar la partida');
            }
        });

        try {
            app(GameEngineService::class)->finishGame($gameId);
            $this->fail('El cierre debía fallar.');
        } catch (RuntimeException $e) {
            $this->assertSame('fallo simulado al cerrar la partida', $e->getMessage());
        }

        // Nada a medias: la partida y la sala siguen abiertas y Redis no la da por terminada.
        $this->assertNotSame('finished', DB::connection('pgsql_trivia')->table('trivia_games')->where('id', $gameId)->value('status'));
        $this->assertNotSame('closed', DB::connection('pgsql_trivia')->table('trivia_rooms')->where('id', (string) $room->id)->value('status'));
        $this->assertFalse(app(GameStateRepositoryInterface::class)->getState($gameId)->isFinished());

        // El reintento sí la cierra.
        $boom = false;
        $state = app(GameEngineService::class)->finishGame($gameId);
        $this->assertTrue($state->isFinished());
        $this->assertSame('finished', DB::connection('pgsql_trivia')->table('trivia_games')->where('id', $gameId)->value('status'));
        $this->assertSame('closed', DB::connection('pgsql_trivia')->table('trivia_rooms')->where('id', (string) $room->id)->value('status'));
    }

    public function test_leaving_the_lobby_refunds_the_entry_and_rejoining_charges_again() : void
    {
        [$room, $currency] = $this->paidRoom();
        $user = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => 100, 'bonus_balance' => 0, 'status' => 'ACTIVE']);
        $join = app(JoinRoomAction::class);

        $join->execute((string) $room->id, (string) $user->id, 'Jugador');
        $this->assertEqualsWithDelta(90.0, (float) $wallet->fresh()->balance, 0.001);

        $rooms = app(RoomServiceInterface::class);
        $rooms->leaveRoom((string) $room->id, (string) $user->id);
        $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001);
        $this->assertSame(0.0, (float) DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', (string) $room->id)->value('paid_amount'));

        // Salir otra vez no devuelve nada más.
        $rooms->leaveRoom((string) $room->id, (string) $user->id);
        $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001);

        // Volver a entrar cobra de nuevo (no reutiliza la entrada ya devuelta).
        $join->execute((string) $room->id, (string) $user->id, 'Jugador');
        $this->assertEqualsWithDelta(90.0, (float) $wallet->fresh()->balance, 0.001);

        // Y si la sala se cancela, se devuelve una sola vez.
        app(TriviaRoomRefundService::class)->refundConfirmedParticipants($room->fresh(), 'cancelada');
        $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001);
    }

    /** @return array{0: TriviaRoom, 1: Currency} */
    private function paidRoom() : array
    {
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);
        $room = TriviaRoom::create([
            'code' => 'FJ' . strtoupper(Str::random(4)), 'title' => 'Sala paga', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15,
            'entry_fee' => 10, 'entry_currency_id' => (string) $currency->id,
        ]);

        return [$room, $currency];
    }
}
