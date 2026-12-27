<?php

declare(strict_types=1);

namespace Tests\Feature\Telegram;

use App\Console\Commands\NotifyTriviaStartingSoonCommand;
use App\Console\Commands\RollupNotificationStatsCommand;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Jobs\SendTelegramNotificationJob;
use App\Models\Notification;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Avisos por Telegram: vinculación con código, webhook del bot, envío en cola, recordatorio de Trivia y métricas. */
class TelegramNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        config(['telegram.bot_token' => 'TEST-TOKEN', 'telegram.bot_username' => 'playrke_bot', 'telegram.webhook_secret' => 'sec-123']);
    }

    #[Test]
    public function el_recordatorio_de_trivia_avisa_una_sola_vez_a_los_inscritos() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        $this->link($user);
        $room = TriviaRoom::create([
            'code' => 'TS' . strtoupper(substr(uniqid(), -6)), 'title' => 'Sala pronto', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 15, 'category' => 'Historia', 'scheduled_at' => now()->addMinutes(6),
        ]);
        TriviaRoom::create([
            'code' => 'TL' . strtoupper(substr(uniqid(), -6)), 'title' => 'Sala lejana', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 15, 'category' => 'Historia', 'scheduled_at' => now()->addHours(3),
        ]);
        DB::connection('pgsql_trivia')->table('trivia_participants')->insert([
            'id' => TriviaRoom::generateSnowflakeId(), 'room_id' => $room->id, 'user_id' => (string) $user->id, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $cmd = app(NotifyTriviaStartingSoonCommand::class);
        $this->assertSame(1, $cmd->notify(app(NotificationService::class)));
        $this->assertSame(0, $cmd->notify(app(NotificationService::class)));

        $n = Notification::where('user_id', $user->id)->where('type', 'TRIVIA_STARTING_SOON')->first();
        $this->assertSame('sent', $n->telegram_status);
        $this->assertStringContainsString("/trivia/room/{$room->code}/lobby", $n->data['url']);
    }

    #[Test]
    public function el_usuario_genera_un_codigo_y_el_bot_lo_vincula() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->postJson('/telegram/link')->assertOk();
        $code = $res->json('code');
        $this->assertStringStartsWith('https://t.me/playrke_bot?start=', $res->json('deep_link'));

        $this->webhook("/start {$code}")->assertOk();

        $link = TelegramLink::where('user_id', $user->id)->first();
        $this->assertSame('555', $link->chat_id);
        $this->assertSame('jugador1', $link->telegram_username);
        $this->assertTrue($link->enabled);
        $this->assertTrue($this->actingAs($user)->getJson('/telegram')->json('linked'));

        // El código es de un solo uso.
        $this->webhook("/start {$code}", '999')->assertOk();
        $this->assertSame(1, TelegramLink::count());
    }

    #[Test]
    public function el_usuario_puede_pausar_y_desconectar_su_telegram() : void
    {
        $user = User::factory()->create();
        $this->link($user);

        $this->actingAs($user)->putJson('/telegram', ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);
        $this->actingAs($user)->deleteJson('/telegram')->assertOk()->assertJsonPath('linked', false);
        $this->assertSame(0, TelegramLink::count());
    }

    #[Test]
    public function el_webhook_rechaza_un_secreto_incorrecto_y_los_grupos() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        Cache::put('telegram:link:ABC', (string) $user->id, 600);

        $this->webhook('/start ABC', '555', 'otro')->assertForbidden();
        $this->webhook('/start ABC', '555', 'sec-123', 'group')->assertOk();
        $this->assertSame(0, TelegramLink::count());
    }

    #[Test]
    public function las_metricas_cuentan_enlaces_y_entregas_por_tipo() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();
        $this->link($u1);
        $this->link($u2, ['chat_id' => '777', 'enabled' => false]);
        app(NotificationService::class)->createTriviaStartingSoonNotification((string) $u1->id, 'Sala', 'ABC123', 5);
        Notification::create(['user_id' => $u1->id, 'type' => 'TRIVIA_STARTING_SOON', 'title' => 'T', 'message' => 'M', 'data' => [], 'is_read' => false, 'telegram_status' => 'failed']);
        app(RollupNotificationStatsCommand::class)->rollup(2);

        Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->givePermissionTo('users.view');

        $res = $this->actingAs($admin)->getJson('/admin/notifications/stats')->assertOk();
        $this->assertSame(2, $res->json('telegram.linked_users'));
        $this->assertSame(1, $res->json('telegram.enabled_users'));
        $this->assertSame(1, $res->json('telegram.sent'));
        $this->assertSame(1, $res->json('telegram.failed'));
        $this->assertEquals(50.0, $res->json('telegram.delivery_pct'));
        $this->assertSame('TRIVIA_STARTING_SOON', $res->json('telegram.by_type.0.type'));
    }

    #[Test]
    public function no_sale_por_telegram_si_el_tipo_no_esta_permitido_o_el_usuario_pausó() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        Queue::fake();
        $user = User::factory()->create();
        $this->link($user);

        app(NotificationService::class)->create((string) $user->id, 'WALLET_UPDATED', 'Saldo', 'Tu saldo cambió');
        Queue::assertNotPushed(SendTelegramNotificationJob::class);

        TelegramLink::first()->update(['enabled' => false]);
        app(NotificationService::class)->createTriviaStartingSoonNotification((string) $user->id, 'Sala', 'ABC123', 5);
        Queue::assertNotPushed(SendTelegramNotificationJob::class);
    }

    #[Test]
    public function si_el_usuario_bloquea_el_bot_se_marca_y_no_se_vuelve_a_intentar() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
        $user = User::factory()->create();
        $this->link($user);

        $n = app(NotificationService::class)->createTriviaStartingSoonNotification((string) $user->id, 'Sala', 'ABC123', 5);

        $this->assertSame('blocked', $n->fresh()->telegram_status);
        $this->assertNotNull(TelegramLink::first()->blocked_at);
        $this->assertFalse($this->actingAs($user)->getJson('/telegram')->json('enabled') && ! $this->actingAs($user)->getJson('/telegram')->json('blocked'));

        $before = count(Http::recorded());
        (new SendTelegramNotificationJob((string) $n->id))->handle(app(\App\Services\Telegram\TelegramService::class));
        $this->assertCount($before, Http::recorded());
    }

    #[Test]
    public function stop_y_resume_pausan_y_reactivan_los_avisos() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        $this->link($user);

        $this->webhook('/stop')->assertOk();
        $this->assertFalse(TelegramLink::first()->enabled);

        $this->webhook('/resume')->assertOk();
        $this->assertTrue(TelegramLink::first()->enabled);
    }

    #[Test]
    public function un_fallo_temporal_de_telegram_se_reintenta() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 429)]);
        $user = User::factory()->create();
        $this->link($user);
        $n = Notification::create(['user_id' => $user->id, 'type' => 'TRIVIA_STARTING_SOON', 'title' => 'T', 'message' => 'M', 'data' => [], 'is_read' => false]);

        $this->expectException(RuntimeException::class);
        (new SendTelegramNotificationJob((string) $n->id))->handle(app(\App\Services\Telegram\TelegramService::class));
    }

    #[Test]
    public function una_notificacion_permitida_sale_por_telegram_y_queda_registrada() : void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        $this->link($user);

        $n = app(NotificationService::class)->createTriviaStartingSoonNotification((string) $user->id, 'Sala <b>X</b>', 'ABC123', 5);

        $this->assertSame('sent', $n->fresh()->telegram_status);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage')
            && $r['chat_id'] === '555' && str_contains($r['text'], '&lt;b&gt;X&lt;/b&gt;') && str_contains($r['text'], '5 minutos'));
    }

    private function link(User $u, array $extra = []) : TelegramLink
    {
        return TelegramLink::create(array_merge(['user_id' => $u->id, 'chat_id' => '555', 'enabled' => true], $extra));
    }

    private function webhook(string $text, string $chatId = '555', string $secret = 'sec-123', string $type = 'private') : \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $secret])->postJson('/telegram/webhook', [
            'message' => ['text' => $text, 'chat' => ['id' => $chatId, 'type' => $type], 'from' => ['username' => 'jugador1']],
        ]);
    }
}
