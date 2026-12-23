<?php

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\RoomService;
use App\Domains\Games\Trivia\Services\TriviaPrivateRoomAccess;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Salas privadas: fuera del lobby, se entra solo con el código (que es la
 * invitación), y adivinarlo está limitado.
 */
class TriviaPrivateRoomTest extends TestCase
{
    use RefreshDatabase;

    private static int $idCounter = 0;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
    }

    // ── "Tengo un código" ────────────────────────────────────────────────────

    #[Test]
    public function a_code_leads_to_the_waiting_room_ignoring_case_spaces_and_hyphens() : void
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true);
        $typed = strtolower(substr($room->code, 0, 4)) . ' - ' . substr($room->code, 4);

        $this->actingAs($player)->post('/trivia/join-code', ['code' => $typed])
            ->assertRedirect("/trivia/room/{$room->code}/lobby");
    }

    #[Test]
    public function a_correct_code_clears_the_failure_counter() : void
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true);

        for ($round = 0; $round < 3; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $this->actingAs($player)->post('/trivia/join-code', ['code' => 'NOPE' . $i . 'ABCD'])
                    ->assertSessionHasErrors('code');
            }

            $this->actingAs($player)->post('/trivia/join-code', ['code' => $room->code])
                ->assertRedirect("/trivia/room/{$room->code}/lobby");
        }
    }

    #[Test]
    public function an_unknown_code_is_rejected_without_saying_whether_a_room_exists() : void
    {
        $player = $this->makePlayer();
        $this->makeRoom('Sala secreta', private: true);

        $this->actingAs($player)->post('/trivia/join-code', ['code' => 'ZZZZZZZZ'])
            ->assertSessionHasErrors(['code' => 'Código de sala no válido.']);
    }

    #[Test]
    public function creating_a_private_room_gives_it_a_private_code() : void
    {
        $dto = app(RoomService::class)->createRoom(['host_id' => $this->nextId(), 'title' => 'Privada', 'visibility' => 'private']);
        $room = TriviaRoom::findOrFail($dto->roomId);

        $this->assertTrue($room->isPrivate());
        $this->assertSame(8, strlen($room->code));
        $this->assertSame($room->code, $dto->code);

        $public = TriviaRoom::findOrFail(app(RoomService::class)->createRoom(['host_id' => $this->nextId(), 'title' => 'Abierta'])->roomId);
        $this->assertFalse($public->isPrivate());
        $this->assertSame(6, strlen($public->code));
    }

    #[Test]
    public function five_wrong_codes_lock_the_user_even_for_the_right_code_and_only_that_user() : void
    {
        $player = $this->makePlayer();
        $other = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($player)->post('/trivia/join-code', ['code' => 'MALO' . $i . 'XYZ'])
                ->assertSessionHasErrors(['code' => 'Código de sala no válido.']);
        }

        $locked = $this->actingAs($player)->post('/trivia/join-code', ['code' => $room->code]);
        $locked->assertSessionHasErrors('code');
        $this->assertStringContainsString('Demasiados intentos', session('errors')->first('code'));

        $this->actingAs($other)->post('/trivia/join-code', ['code' => $room->code])
            ->assertRedirect("/trivia/room/{$room->code}/lobby");
    }

    // ── Unirse ───────────────────────────────────────────────────────────────

    #[Test]
    public function joining_a_private_room_by_id_requires_its_code() : void
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true);

        $this->actingAs($player)->postJson("/trivia-game/room/{$room->id}/join")
            ->assertForbidden()
            ->assertJsonPath('message', 'Código de sala no válido.');

        $this->actingAs($player)->postJson("/trivia-game/room/{$room->id}/join", ['code' => 'ZZZZZZZZ'])
            ->assertForbidden();

        $this->assertDatabaseMissing('trivia_participants', ['room_id' => (string) $room->id, 'user_id' => (string) $player->id], 'pgsql_trivia');

        $this->actingAs($player)->postJson("/trivia-game/room/{$room->id}/join", ['code' => $room->code])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('trivia_participants', ['room_id' => (string) $room->id, 'user_id' => (string) $player->id], 'pgsql_trivia');
    }

    #[Test]
    public function joining_by_id_also_counts_toward_the_lockout() : void
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($player)->postJson("/trivia-game/room/{$room->id}/join", ['code' => 'X' . $i . 'YYYYYY'])
                ->assertForbidden();
        }

        $this->actingAs($player)->postJson("/trivia-game/room/{$room->id}/join", ['code' => $room->code])
            ->assertStatus(429);
    }

    #[Test]
    public function making_a_public_room_private_replaces_its_already_listed_code() : void
    {
        $service = app(RoomService::class);
        $room = TriviaRoom::findOrFail($service->createRoom(['host_id' => $this->nextId(), 'title' => 'Abierta'])->roomId);
        $publicCode = $room->code;

        $dto = $service->updateRoomConfig((string) $room->id, ['visibility' => 'private']);

        $room->refresh();
        $this->assertTrue($room->isPrivate());
        $this->assertNotSame($publicCode, $room->code);
        $this->assertSame(8, strlen($room->code));
        $this->assertSame($room->code, $dto->code);

        // Editar otra cosa de una sala ya privada no cambia su código.
        $service->updateRoomConfig((string) $room->id, ['visibility' => 'private', 'title' => 'Otro título']);
        $this->assertSame($room->code, $room->fresh()->code);
    }

    #[Test]
    public function only_admins_can_regenerate_a_code_from_the_panel() : void
    {
        $service = app(RoomService::class);
        $room = TriviaRoom::findOrFail($service->createRoom(['host_id' => $this->nextId(), 'title' => 'Privada', 'visibility' => 'private'])->roomId);
        $old = $room->code;

        // El middleware de rol redirige a quien no es admin; lo que importa es
        // que el código no cambie ni se informe un éxito.
        $this->actingAs($this->makePlayer())
            ->post("/trivia-rooms/{$room->id}/regenerate-code")
            ->assertRedirect()
            ->assertSessionMissing('success');
        $this->assertSame($old, $room->fresh()->code);

        $this->actingAs($this->makeUserWithRole('admin'))
            ->post("/trivia-rooms/{$room->id}/regenerate-code")
            ->assertSessionHas('success');
        $this->assertNotSame($old, $room->fresh()->code);
    }

    #[Test]
    public function only_private_rooms_waiting_to_start_can_get_a_new_code() : void
    {
        $service = app(RoomService::class);
        $public = TriviaRoom::findOrFail($service->createRoom(['host_id' => $this->nextId(), 'title' => 'Abierta'])->roomId);

        try {
            $service->regenerateAccessCode((string) $public->id);
            $this->fail('Una sala pública no tiene código de acceso que regenerar.');
        } catch (TriviaRoomException $e) {
            $this->assertSame(422, $e->httpStatus());
        }

        $private = TriviaRoom::findOrFail($service->createRoom(['host_id' => $this->nextId(), 'title' => 'Privada', 'visibility' => 'private'])->roomId);
        $private->update(['status' => 'playing']);

        $this->expectException(TriviaRoomException::class);
        $service->regenerateAccessCode((string) $private->id);
    }

    // ── Código y servicio ────────────────────────────────────────────────────

    #[Test]
    public function private_codes_are_long_unambiguous_and_unique() : void
    {
        $access = app(TriviaPrivateRoomAccess::class);
        $codes = array_map(fn () => $access->generateCode(), range(1, 200));

        $this->assertCount(200, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{8}$/', $code);
        }
    }

    // ── Lobby ────────────────────────────────────────────────────────────────

    #[Test]
    public function private_rooms_are_hidden_from_the_lobby_except_for_their_host_and_participants() : void
    {
        $stranger = $this->makePlayer();
        $host = $this->makePlayer();
        $participant = $this->makePlayer();

        $this->makeRoom('Sala abierta');
        $private = $this->makeRoom('Sala secreta', private: true, hostId: (string) $host->id);
        $this->registerParticipant($private, $participant);

        $this->assertSame(['Sala abierta'], $this->lobbyTitles($stranger));
        $this->assertEqualsCanonicalizing(['Sala abierta', 'Sala secreta'], $this->lobbyTitles($host));
        $this->assertEqualsCanonicalizing(['Sala abierta', 'Sala secreta'], $this->lobbyTitles($participant));
    }

    #[Test]
    public function public_rooms_never_ask_for_a_code() : void
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom('Sala abierta');

        $this->actingAs($player)->postJson("/trivia-game/room/{$room->id}/join")
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function regenerating_the_code_invalidates_the_old_one_everywhere() : void
    {
        $service = app(RoomService::class);
        $room = TriviaRoom::findOrFail($service->createRoom(['host_id' => $this->nextId(), 'title' => 'Privada', 'visibility' => 'private'])->roomId);
        $old = $room->code;

        $dto = $service->regenerateAccessCode((string) $room->id);
        $room->refresh();

        $this->assertNotSame($old, $room->code);
        // La copia en Redis no debe quedarse con el código viejo.
        $this->assertSame($room->code, $service->getRoom((string) $room->id)->code);
        $this->assertSame($room->code, $dto->code);

        $player = $this->makePlayer();
        $this->actingAs($player)->post('/trivia/join-code', ['code' => $old])->assertSessionHasErrors('code');
        $this->actingAs($player)->get("/trivia/room/{$old}/lobby")->assertNotFound();
    }

    #[Test]
    public function searching_by_code_or_counting_rooms_does_not_reveal_a_private_room() : void
    {
        $stranger = $this->makePlayer();
        $private = $this->makeRoom('Sala secreta', private: true, category: 'Cine');

        $this->actingAs($stranger)
            ->get('/trivia/lobby?search=' . substr($private->code, 0, 4))
            ->assertInertia(fn ($page) => $page->has('rooms', 0));

        $this->actingAs($stranger)
            ->get('/trivia/lobby')
            ->assertInertia(fn ($page) => $page
                ->where('stats.total', 0)
                ->where('stats.waiting', 0)
                ->where('categories', []));
    }

    #[Test]
    public function someone_already_inside_can_come_back_without_the_code() : void
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true);
        $this->registerParticipant($room, $player);

        $this->actingAs($player)->postJson("/trivia-game/room/{$room->id}/join")
            ->assertOk()
            ->assertJsonPath('already_joined', true);
    }

    #[Test]
    public function the_admin_room_page_gives_the_invitation_link_only_for_private_rooms() : void
    {
        $admin = $this->makeUserWithRole('admin');
        $service = app(RoomService::class);
        $private = TriviaRoom::findOrFail($service->createRoom(['host_id' => $this->nextId(), 'title' => 'Privada', 'visibility' => 'private'])->roomId);
        $public = TriviaRoom::findOrFail($service->createRoom(['host_id' => $this->nextId(), 'title' => 'Abierta'])->roomId);

        $this->actingAs($admin)->get("/trivia-rooms/{$private->id}")
            ->assertInertia(fn ($page) => $page
                ->where('invite.code', $private->code)
                ->where('invite.url', url("/trivia/room/{$private->code}/lobby")));

        $this->actingAs($admin)->get("/trivia-rooms/{$public->id}")
            ->assertInertia(fn ($page) => $page->where('invite', null));
    }

    #[Test]
    public function the_host_cannot_join_their_own_private_room_as_a_player() : void
    {
        $host = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true, hostId: (string) $host->id);

        // El anfitrión no necesita código, pero tampoco puede jugar su propia sala.
        $this->actingAs($host)->postJson("/trivia-game/room/{$room->id}/join")
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function the_waiting_room_of_a_private_room_exposes_its_visibility() : void
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom('Sala secreta', private: true);

        $this->actingAs($player)->get("/trivia/room/{$room->code}/lobby")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('room.visibility', 'private')
                ->where('room.code', $room->code));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return array<int, string> */
    private function lobbyTitles(User $user) : array
    {
        $titles = [];
        $this->actingAs($user)->get('/trivia/lobby')
            ->assertInertia(function($page) use (&$titles) {
                $titles = collect($page->toArray()['props']['rooms'])->pluck('title')->all();

                return $page;
            });

        return $titles;
    }

    private function makePlayer() : User
    {
        return $this->makeUserWithRole('player');
    }

    private function makeRoom(string $title, bool $private = false, ?string $hostId = null, ?string $category = null) : TriviaRoom
    {
        return TriviaRoom::create([
            'code' => $private ? app(TriviaPrivateRoomAccess::class)->generateCode() : 'PB' . strtoupper(Str::random(4)),
            'visibility' => $private ? 'private' : 'public',
            'title' => $title,
            'category' => $category,
            'host_id' => $hostId ?? $this->nextId(),
            'status' => 'waiting',
            'max_players' => 10,
            'question_count' => 5,
            'time_per_question' => 15,
        ]);
    }

    private function makeUserWithRole(string $name) : User
    {
        $role = Role::where('name', $name)->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => $name, 'guard_name' => 'web', 'prefix' => strtoupper($name), 'type' => 'web', 'status' => true]);
            $role->id = $this->nextId();
            $role->save();
            $role->refresh();
        }

        $user = User::factory()->create();
        $user->assignRole($name);

        return $user;
    }

    private function nextId() : string
    {
        return (string) (520000000000000000 + (++self::$idCounter));
    }

    private function registerParticipant(TriviaRoom $room, User $user) : void
    {
        DB::connection('pgsql_trivia')->table('trivia_participants')->insert([
            'id' => (string) Str::random(20),
            'room_id' => (string) $room->id,
            'user_id' => (string) $user->id,
            'status' => 'confirmed',
            'registered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
