<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\RoomService;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Currency;
use App\Models\Games\Trivia\TriviaParticipant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Con jugadores inscritos (y su entrada pagada) la economía de la sala no se puede cambiar. */
class TriviaRoomEditWithPlayersTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
    }

    #[Test]
    public function a_room_without_players_can_still_change_everything() : void
    {
        $room = $this->room(['entry_fee' => 5, 'entry_currency_id' => '1']);
        $this->enroll($room, 2, 'abandoned');   // quienes abandonaron el lobby ya no cuentan

        app(RoomService::class)->updateRoomConfig((string) $room->id, ['entry_fee' => 9, 'prize_amount' => 3, 'max_players' => 2]);

        $this->assertEquals(9, $room->fresh()->entry_fee);
    }

    #[Test]
    public function changes_in_favour_of_players_and_cosmetic_ones_are_allowed() : void
    {
        $room = $this->room(['entry_fee' => 5, 'entry_currency_id' => '1', 'prize_amount' => 50, 'prize_currency_id' => '1', 'platform_rake_percent' => 10]);
        $this->enroll($room, 2);

        app(RoomService::class)->updateRoomConfig((string) $room->id, [
            'title' => 'Nuevo título', 'prize_amount' => 80, 'platform_rake_percent' => 5, 'max_players' => 30,
            // lo que el formulario reenvía sin cambios no cuenta como cambio
            'entry_fee' => 5.0, 'entry_currency_id' => '1', 'prize_currency_id' => '1', 'prize_payouts' => null,
        ]);

        $fresh = $room->fresh();
        $this->assertSame('Nuevo título', $fresh->title);
        $this->assertEquals(80, $fresh->prize_amount);
        $this->assertEquals(5, $fresh->platform_rake_percent);
        $this->assertSame(30, (int) $fresh->max_players);
    }

    #[Test]
    public function economy_cannot_change_once_players_are_enrolled() : void
    {
        $room = $this->room(['entry_fee' => 5, 'entry_currency_id' => '1', 'prize_amount' => 50, 'prize_currency_id' => '1', 'platform_rake_percent' => 10]);
        $this->enroll($room, 2);

        foreach ([
            ['entry_fee' => 1], ['entry_currency_id' => '2'], ['prize_amount' => 10], ['sponsor_prize' => -1 + 0.0],
            ['platform_rake_percent' => 25], ['prize_model' => 'pool'], ['prize_payouts' => [['rank' => 1, 'percent' => 1]]],
            ['fee_by_currency' => ['1' => 9.0]],
        ] as $change) {
            try {
                app(RoomService::class)->updateRoomConfig((string) $room->id, $change);
                $this->fail('Debía rechazar ' . json_encode($change));
            } catch (TriviaRoomException $e) {
                $this->assertSame(409, $e->httpStatus(), json_encode($change));
            }
        }

        $fresh = $room->fresh();
        $this->assertEquals(5, $fresh->entry_fee);
        $this->assertEquals(50, $fresh->prize_amount);
        $this->assertEquals(10, $fresh->platform_rake_percent);
    }

    #[Test]
    public function max_players_cannot_drop_below_the_enrolled_count() : void
    {
        $room = $this->room();
        $this->enroll($room, 3);

        $this->expectException(TriviaRoomException::class);
        $this->expectExceptionMessageMatches('/3 ya inscritos/');
        app(RoomService::class)->updateRoomConfig((string) $room->id, ['max_players' => 2]);
    }

    #[Test]
    public function the_admin_form_accepts_fee_by_currency_for_active_numeric_currency_ids() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $role = new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'ADMIN', 'type' => 'web', 'status' => true]);
        $role->id = '500000000000000002';
        $role->save();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $usd = Currency::updateOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT', 'status' => 'ACTIVE']);
        $room = $this->room(['entry_fee' => 5, 'entry_currency_id' => (string) $usd->id]);

        // La clave numérica llega al servidor como entero (PHP convierte "5" en 5): debe validarse igual.
        $this->actingAs($admin)->put(route('trivia-rooms-admin.update', $room->id), [
            'title' => 'Con cuota por moneda', 'max_players' => 10,
            'fee_by_currency' => [(string) $usd->id => 7.5],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Con cuota por moneda', $room->fresh()->title);

        // Una moneda inexistente sigue rechazándose.
        $this->actingAs($admin)->put(route('trivia-rooms-admin.update', $room->id), [
            'title' => 'Otra', 'max_players' => 10,
            'fee_by_currency' => ['999999999999' => 3],
        ])->assertSessionHasErrors('fee_by_currency');
    }

    #[Test]
    public function the_admin_form_with_players_is_rejected_with_a_message_and_the_edit_page_warns() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $role = new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'ADMIN', 'type' => 'web', 'status' => true]);
        $role->id = '500000000000000001';
        $role->save();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $usd = Currency::updateOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT', 'status' => 'ACTIVE']);
        $room = $this->room(['entry_fee' => 5, 'entry_currency_id' => (string) $usd->id]);
        $this->enroll($room, 2);

        $this->actingAs($admin)->get(route('trivia-rooms-admin.edit', $room->id))
            ->assertInertia(fn ($page) => $page->where('enrolledPlayers', 2));

        $res = $this->actingAs($admin)->put(route('trivia-rooms-admin.update', $room->id), [
            // Sin cuotas en el formulario: el controlador lo traduce a «sala gratuita», un cambio de economía.
            'title' => 'Sala editada', 'max_players' => 10,
        ]);
        $res->assertSessionHas('error');
        $this->assertStringContainsString('inscrito', session('error'));
        $this->assertEquals(5, $room->fresh()->entry_fee);
    }

    private function enroll(TriviaRoom $room, int $n, string $status = 'confirmed') : void
    {
        for ($i = 0; $i < $n; $i++) {
            TriviaParticipant::create([
                'room_id' => (string) $room->id, 'user_id' => (string) (900 + $i), 'status' => $status,
                'registered_at' => now(), 'paid_amount' => $room->entry_fee ?? 0, 'paid_currency_id' => $room->entry_currency_id,
            ]);
        }
    }

    private function room(array $extra = []) : TriviaRoom
    {
        return TriviaRoom::create(array_merge([
            'code' => 'ED' . strtoupper(substr(uniqid(), -6)), 'title' => 'Sala', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 5, 'time_per_question' => 15,
        ], $extra));
    }
}
