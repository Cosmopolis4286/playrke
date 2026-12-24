<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopInvitation;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/** Invitaciones directas de Stop: solo el anfitrión invita, solo el invitado ve y acepta, y la sala privada sigue cerrada a los demás. */
class StopInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $guest;

    private User $host;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        $this->withoutMiddleware(RoleMiddleware::class);
        Queue::fake();
        $this->host = User::factory()->create(['username' => 'anfitrion']);
        $this->guest = User::factory()->create(['username' => 'Invitada']);
    }

    #[Test]
    public function a_failing_decline_notice_does_not_break_declining() : void
    {
        $game = $this->room('Sala');
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $this->mock(\App\Contracts\NotificationRepositoryInterface::class)->shouldReceive('create')->andThrow(new RuntimeException('down'));

        $this->actingAs($this->guest)->postJson(route('stop.invitations.decline', StopInvitation::query()->value('id')))->assertOk();

        $this->assertDatabaseHas('stop_invitations', ['game_id' => $game->id, 'status' => 'declined']);
    }

    #[Test]
    public function a_failing_notification_does_not_break_the_invitation() : void
    {
        $game = $this->room('Sala');
        $this->mock(\App\Contracts\NotificationRepositoryInterface::class)->shouldReceive('create')->andThrow(new RuntimeException('down'));

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();

        $this->assertDatabaseHas('stop_invitations', ['game_id' => $game->id, 'invitee_id' => $this->guest->id]);
    }

    #[Test]
    public function a_full_room_keeps_the_invitation_pending() : void
    {
        $game = $this->room('Sala', maxPlayers: 1);
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $id = StopInvitation::query()->value('id');

        $this->actingAs($this->guest)->postJson(route('stop.invitations.accept', $id))->assertStatus(409);
        $this->assertDatabaseHas('stop_invitations', ['id' => $id, 'status' => 'pending']);
    }

    #[Test]
    public function a_guest_accepts_and_joins_a_private_room_that_is_otherwise_closed_to_them() : void
    {
        $game = $this->room('Sala secreta', 'private');
        $this->actingAs($this->guest)->postJson(route('stop.games.join-public', $game->id))->assertStatus(404);

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $list = $this->actingAs($this->guest)->getJson(route('stop.invitations.index'))->assertOk()->json('invitations');
        $this->assertSame(['Sala secreta'], array_column($list, 'title'));
        $this->assertSame('anfitrion', $list[0]['host']);
        $this->assertArrayNotHasKey('code', $list[0]);

        $this->actingAs($this->guest)->postJson(route('stop.invitations.accept', $list[0]['id']))->assertOk()->assertJsonPath('game_id', (string) $game->id);

        $this->assertDatabaseHas('stop_players', ['game_id' => $game->id, 'user_id' => $this->guest->id]);
        $this->assertDatabaseHas('stop_invitations', ['game_id' => $game->id, 'status' => 'accepted']);
        $this->assertSame([], $this->actingAs($this->guest)->getJson(route('stop.invitations.index'))->json('invitations'));
    }

    #[Test]
    public function a_guest_who_accepted_and_left_can_be_invited_again_and_notified() : void
    {
        $game = $this->room('Sala secreta', 'private');
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $id = StopInvitation::query()->value('id');
        $this->actingAs($this->guest)->postJson(route('stop.invitations.accept', $id))->assertOk();
        $this->actingAs($this->guest)->postJson(route('stop.games.leave', $game->id))->assertOk();
        $this->assertSame(1, Notification::query()->where('type', 'STOP_INVITATION')->count());

        // Fuera de la sala y sin código: sin una invitación nueva no puede volver.
        $this->actingAs($this->guest)->postJson(route('stop.invitations.accept', $id))->assertStatus(404);

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();

        $this->assertSame(1, StopInvitation::query()->count(), 'se reabre la misma invitación');
        $this->assertDatabaseHas('stop_invitations', ['id' => $id, 'status' => 'pending']);
        $this->assertSame(2, Notification::query()->where('type', 'STOP_INVITATION')->count());
        $this->actingAs($this->guest)->postJson(route('stop.invitations.accept', $id))->assertOk();
        $this->assertDatabaseHas('stop_players', ['game_id' => $game->id, 'user_id' => $this->guest->id]);
    }

    #[Test]
    public function a_private_invitation_never_shows_up_for_anyone_else_nor_in_the_lobby() : void
    {
        $game = $this->room('Sala secreta', 'private');
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $other = User::factory()->create();

        $this->assertSame([], $this->actingAs($other)->getJson(route('stop.invitations.index'))->json('invitations'));
        $this->assertSame([], $this->actingAs($other)->getJson(route('stop.lobby'))->json('rooms'));
        $this->assertSame([], $this->actingAs($this->guest)->getJson(route('stop.lobby'))->json('rooms'));

        $id = StopInvitation::query()->value('id');
        $this->actingAs($other)->postJson(route('stop.invitations.accept', $id))->assertStatus(404);
        $this->actingAs($other)->postJson(route('stop.invitations.decline', $id))->assertStatus(404);
        $this->assertDatabaseMissing('stop_players', ['game_id' => $game->id, 'user_id' => $other->id]);
    }

    #[Test]
    public function a_room_has_a_cap_on_invitations() : void
    {
        config(['stop.invitations.max_per_game' => 2]);
        $game = $this->room('Sala');

        foreach (['uno', 'dos'] as $name) {
            User::factory()->create(['username' => $name]);
            $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => $name])->assertOk();
        }

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertStatus(429);
        // Reinvitar a alguien que ya tiene invitación no cuenta contra el tope.
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'uno'])->assertOk();
    }

    #[Test]
    public function an_invitation_to_a_room_that_started_or_was_cancelled_expires() : void
    {
        $game = $this->room('Sala');
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $id = StopInvitation::query()->value('id');

        $game->update(['status' => 'cancelled']);

        $this->assertSame([], $this->actingAs($this->guest)->getJson(route('stop.invitations.index'))->json('invitations'));
        $this->actingAs($this->guest)->postJson(route('stop.invitations.accept', $id))->assertStatus(404);
        $this->assertDatabaseHas('stop_invitations', ['id' => $id, 'status' => 'expired']);
    }

    #[Test]
    public function declining_closes_it_and_the_host_cannot_reinvite() : void
    {
        $game = $this->room('Sala');
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $id = StopInvitation::query()->value('id');

        $this->actingAs($this->guest)->postJson(route('stop.invitations.decline', $id))->assertOk();
        $this->actingAs($this->guest)->postJson(route('stop.invitations.decline', $id))->assertOk(); // idempotente

        $this->assertDatabaseHas('stop_invitations', ['id' => $id, 'status' => 'declined']);
        // El anfitrión recibe un solo aviso (la segunda llamada no repite) y solo con el nombre de usuario del invitado.
        $notice = Notification::query()->where('user_id', $this->host->id)->where('type', 'STOP_INVITATION_DECLINED')->sole();
        $this->assertStringContainsString('Invitada', $notice->message);
        $this->assertStringContainsString('Sala', $notice->message);
        $this->assertEqualsCanonicalizing(['invitee' => 'Invitada', 'room_title' => 'Sala', 'url' => '/stop'], (array) $notice->data); // MySQL reordena las claves del JSON
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertStatus(409);
        $this->actingAs($this->guest)->postJson(route('stop.invitations.accept', $id))->assertStatus(404);
    }

    #[Test]
    public function inviting_twice_does_not_send_a_second_notification() : void
    {
        $game = $this->room('Sala');

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();

        $this->assertSame(1, StopInvitation::query()->count());
        $this->assertSame(1, Notification::query()->where('type', 'STOP_INVITATION')->count());
    }

    #[Test]
    public function it_rejects_unknown_users_yourself_and_players_already_inside() : void
    {
        $game = $this->room('Sala');
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $this->guest->id]);

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'nadie'])->assertStatus(404);
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'ANFITRION'])->assertStatus(422);
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'invitada'])->assertStatus(409);
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), [])->assertStatus(422);
    }

    #[Test]
    public function only_the_host_can_invite_and_only_while_the_room_waits() : void
    {
        $game = $this->room('Sala');
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertStatus(403);

        $game->update(['status' => 'playing']);
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertStatus(409);
        $this->assertSame(0, StopInvitation::query()->count());
    }

    #[Test]
    public function the_balance_report_counts_invitations_without_naming_anyone() : void
    {
        $game = $this->room('Sala');
        foreach (['a1', 'a2', 'a3'] as $name) {
            User::factory()->create(['username' => $name]);
            $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => $name])->assertOk();
        }
        $ids = StopInvitation::query()->orderBy('id')->pluck('id');
        $this->actingAs(User::query()->where('username', 'a1')->first())->postJson(route('stop.invitations.accept', $ids[0]))->assertOk();
        $this->actingAs(User::query()->where('username', 'a2')->first())->postJson(route('stop.invitations.decline', $ids[1]))->assertOk();

        $report = app(\App\Domains\Games\Stop\Services\StopBalanceReport::class)->generate();

        $this->assertSame(['sent' => 3, 'by_status' => ['accepted' => 1, 'declined' => 1, 'pending' => 1], 'acceptance_rate' => 0.5], $report['invitations']);
    }

    #[Test]
    public function the_entry_page_ships_the_pending_invitations_and_the_endpoints_require_login() : void
    {
        $game = $this->room('Sala');
        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'Invitada'])->assertOk();

        $this->actingAs($this->guest)->get(route('stop.index'))->assertInertia(fn ($page) => $page->component('Games/Stop/Index')
            ->has('invitations', 1)->where('invitations.0.title', 'Sala'));

        auth()->logout();
        $this->getJson(route('stop.invitations.index'))->assertStatus(401);
    }

    #[Test]
    public function the_host_invites_by_username_and_the_guest_is_notified_without_the_room_code() : void
    {
        $game = $this->room('Sala secreta', 'private');

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => 'invitada'])->assertOk();

        $this->assertDatabaseHas('stop_invitations', ['game_id' => $game->id, 'invitee_id' => $this->guest->id, 'status' => 'pending']);
        $notification = Notification::query()->where('user_id', $this->guest->id)->where('type', 'STOP_INVITATION')->sole();
        $this->assertStringContainsString('Sala secreta', $notification->message);
        $this->assertStringContainsString('anfitrion', $notification->message);
        $this->assertStringNotContainsString(StopRoom::query()->first()->code, json_encode($notification->toArray()));
    }

    private function room(string $title, string $visibility = 'public', int $maxPlayers = 20) : StopGame
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => $title, 'host_id' => $this->host->id, 'locale' => 'es', 'visibility' => $visibility,
            'status' => 'waiting', 'max_players' => $maxPlayers, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'waiting']);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $this->host->id]);

        return $game;
    }
}
