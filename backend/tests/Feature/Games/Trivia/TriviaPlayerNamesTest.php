<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaPlayerName;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use stdClass;
use Tests\TestCase;

/** Ante otros jugadores solo se muestra el nombre de usuario, nunca nombre y apellido. */
class TriviaPlayerNamesTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Queue::fake();
        $this->withoutMiddleware(RoleMiddleware::class);
    }

    public function test_player_facing_trivia_code_does_not_read_first_or_last_name() : void
    {
        $files = [
            app_path('Http/Controllers/Games/Trivia/Game/TriviaGameController.php'),
            app_path('Http/Controllers/Games/Trivia/Game/TriviaGamesController.php'),
            app_path('Domains/Games/Trivia/Services/RoomService.php'),
            app_path('Domains/Games/Trivia/Services/TriviaBattleService.php'),
        ];
        $offenders = array_values(array_filter($files, fn ($f) => preg_match('/first_name|last_name/', (string) file_get_contents($f))));

        $this->assertSame([], array_map('basename', $offenders), 'Estos archivos exponen nombre y apellido a otros jugadores: usar TriviaPlayerName.');
    }

    public function test_the_name_helper_uses_the_username_with_a_fallback() : void
    {
        $this->assertSame('ana_trivia', TriviaPlayerName::forUser((object) ['username' => ' ana_trivia ', 'first_name' => 'Ana', 'last_name' => 'Pérez']));
        $this->assertSame('Jugador', TriviaPlayerName::forUser(new stdClass));
        $this->assertSame('Jugador', TriviaPlayerName::forUser((object) ['username' => '  ', 'first_name' => 'Ana']));
    }

    public function test_the_waiting_room_lists_usernames_and_never_full_names() : void
    {
        $room = TriviaRoom::create([
            'code' => 'NM' . strtoupper(Str::random(4)), 'title' => 'Nombres', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 15,
        ]);
        $ana = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez Gómez', 'username' => 'ana_trivia']);
        $viewer = User::factory()->create(['first_name' => 'Luis', 'last_name' => 'Rojas', 'username' => 'luis_r']);
        app(JoinRoomAction::class)->execute((string) $room->id, (string) $ana->id, TriviaPlayerName::forUser($ana));

        $response = $this->actingAs($viewer)->get("/trivia/room/{$room->code}/lobby")->assertOk();

        $response->assertInertia(fn ($page) => $page->where('initialPlayers.0.name', 'ana_trivia'));
        $this->assertStringNotContainsString('Pérez', json_encode($response->viewData('page')['props']));
        $this->assertStringNotContainsString('Gómez', json_encode($response->viewData('page')['props']));
    }
}
