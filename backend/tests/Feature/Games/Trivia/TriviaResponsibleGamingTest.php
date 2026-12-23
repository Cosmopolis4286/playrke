<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Contracts\RoomServiceInterface;
use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Wallet\Models\Wallet;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\User;
use App\Services\Games\ResponsibleGamingService;
use Database\Seeders\MovementTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Los límites de gasto y la autoexclusión (los de Bingo) también frenan las salas de pago de Trivia. */
class TriviaResponsibleGamingTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private Currency $usd;

    protected function setUp() : void
    {
        parent::setUp();
        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();
        Redis::flushall();
        Queue::fake();
        $this->usd = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);
    }

    #[Test]
    public function a_join_is_rejected_while_another_spending_of_the_same_player_is_in_progress() : void
    {
        [$player, $wallet] = $this->player();
        $room = $this->room(10);
        config(['bingo.responsible_gaming_lock_wait_seconds' => 0]);

        // Otra compra o inscripción del mismo jugador (Bingo, otra sala de Trivia) tiene el candado.
        $held = \Illuminate\Support\Facades\Cache::lock('responsible-gaming:spend:' . $player->id, 60);
        $this->assertTrue($held->get());

        try {
            app(JoinRoomAction::class)->execute((string) $room->id, (string) $player->id, 'Jugador');
            $this->fail('Debía rechazarse mientras otro gasto del jugador está en curso.');
        } catch (TriviaRoomException $e) {
            $this->assertSame(409, $e->httpStatus());
        }
        $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001);
        $this->assertSame(0, $this->participants($room));

        $held->release();
        app(JoinRoomAction::class)->execute((string) $room->id, (string) $player->id, 'Jugador');
        $this->assertSame(1, $this->participants($room));
    }

    #[Test]
    public function a_self_excluded_player_cannot_join_a_paid_room_but_can_join_a_free_one() : void
    {
        [$player, $wallet] = $this->player();
        app(ResponsibleGamingService::class)->selfExclude((string) $player->id, 7);
        $paid = $this->room(10);

        try {
            app(JoinRoomAction::class)->execute((string) $paid->id, (string) $player->id, 'Jugador');
            $this->fail('Un autoexcluido no debía poder entrar a una sala de pago.');
        } catch (TriviaRoomException $e) {
            $this->assertSame(403, $e->httpStatus());
        }

        $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001);
        $this->assertSame(0, $this->participants($paid));
        $this->assertSame('self_excluded', DB::connection('pgsql_trivia')->table('trivia_blocked_joins')->value('reason'));

        // Una sala gratuita no gasta dinero: sigue abierta.
        $free = $this->room(0);
        app(JoinRoomAction::class)->execute((string) $free->id, (string) $player->id, 'Jugador');
        $this->assertSame(1, $this->participants($free));
    }

    #[Test]
    public function leaving_the_lobby_frees_the_spent_amount_again() : void
    {
        [$player] = $this->player();
        app(ResponsibleGamingService::class)->setLimits((string) $player->id, ['daily' => 15]);
        $join = app(JoinRoomAction::class);
        $room = $this->room(10);

        $join->execute((string) $room->id, (string) $player->id, 'Jugador');
        app(RoomServiceInterface::class)->leaveRoom((string) $room->id, (string) $player->id);

        $this->assertEqualsWithDelta(0.0, app(ResponsibleGamingService::class)->state((string) $player->id)['spent']['daily'], 0.001);

        // Con el gasto devuelto, otra sala de 10 vuelve a caber en el límite de 15.
        $join->execute((string) $this->room(10)->id, (string) $player->id, 'Jugador');
        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_blocked_joins')->count());
    }

    #[Test]
    public function the_admin_metrics_report_only_counts() : void
    {
        [$player] = $this->player();
        app(ResponsibleGamingService::class)->setLimits((string) $player->id, ['daily' => 5]);

        try {
            app(JoinRoomAction::class)->execute((string) $this->room(10)->id, (string) $player->id, 'Jugador');
        } catch (TriviaRoomException) {
        }

        Permission::firstOrCreate(['name' => 'games.trivia.rooms.manage', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->givePermissionTo('games.trivia.rooms.manage');

        $res = $this->actingAs($admin)->getJson('/trivia/metrics/responsible-gaming')->assertOk();
        $res->assertJsonPath('players_with_limits', 1)
            ->assertJsonPath('blocked.total', 1)
            ->assertJsonPath('blocked.users', 1)
            ->assertJsonPath('blocked.by_reason.limit_exceeded', 1)
            ->assertJsonPath('blocked.by_period.daily', 1)
            ->assertJsonPath('blocked_pct', 100);
        $this->assertStringNotContainsString((string) $player->id, json_encode($res->json()));
        $this->actingAs(User::factory()->create())->getJson('/trivia/metrics/responsible-gaming')->assertForbidden();
    }

    #[Test]
    public function the_player_can_manage_their_limits_from_the_trivia_routes() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $player = User::factory()->create();

        $this->actingAs($player)->get('/trivia/responsible-gaming')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Games/Bingo/ResponsibleGaming')->where('basePath', '/trivia/responsible-gaming'));
        $this->actingAs($player)->putJson('/trivia/responsible-gaming/limits', ['daily' => 25])->assertOk()->assertJsonPath('limits.daily', 25);
        $this->actingAs($player)->getJson('/trivia/responsible-gaming/data')->assertOk()->assertJsonStructure(['limits', 'spent', 'spent_by_game']);
        $this->actingAs($player)->postJson('/trivia/responsible-gaming/self-exclude', ['days' => 7])->assertOk();
    }

    #[Test]
    public function the_spending_limit_counts_what_was_paid_in_trivia_and_blocks_the_next_room() : void
    {
        [$player, $wallet] = $this->player();
        app(ResponsibleGamingService::class)->setLimits((string) $player->id, ['daily' => 15]);
        $join = app(JoinRoomAction::class);

        $first = $this->room(10);
        $join->execute((string) $first->id, (string) $player->id, 'Jugador');
        $this->assertEqualsWithDelta(90.0, (float) $wallet->fresh()->balance, 0.001);

        $state = app(ResponsibleGamingService::class)->state((string) $player->id);
        $this->assertEqualsWithDelta(10.0, $state['spent']['daily'], 0.001);
        $this->assertEqualsWithDelta(10.0, $state['spent_by_game']['daily']['trivia'], 0.001);
        $this->assertEqualsWithDelta(0.0, $state['spent_by_game']['daily']['bingo'], 0.001);

        // 10 + 10 supera el límite diario de 15: no se cobra ni se inscribe.
        $second = $this->room(10);

        try {
            $join->execute((string) $second->id, (string) $player->id, 'Jugador');
            $this->fail('La segunda sala debía frenarse por el límite.');
        } catch (TriviaRoomException $e) {
            $this->assertSame(422, $e->httpStatus());
            $this->assertStringContainsString('límite de gasto diario', $e->getMessage());
        }

        $this->assertEqualsWithDelta(90.0, (float) $wallet->fresh()->balance, 0.001);
        $this->assertSame(0, $this->participants($second));
        $blocked = DB::connection('pgsql_trivia')->table('trivia_blocked_joins')->first();
        $this->assertSame('limit_exceeded', $blocked->reason);
        $this->assertSame('daily', $blocked->period);
    }

    private function participants(TriviaRoom $room) : int
    {
        return DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', (string) $room->id)->count();
    }

    /** @return array{0: User, 1: Wallet} */
    private function player() : array
    {
        $user = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $this->usd->id, 'balance' => 100, 'bonus_balance' => 0, 'status' => 'ACTIVE']);

        return [$user, $wallet];
    }

    private function room(float $fee) : TriviaRoom
    {
        return TriviaRoom::create(array_merge([
            'code' => 'RG' . strtoupper(Str::random(4)), 'title' => 'Juego responsable', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 15,
        ], $fee > 0 ? ['entry_fee' => $fee, 'entry_currency_id' => (string) $this->usd->id] : []));
    }
}
