<?php

namespace Tests\Feature\Wallet;

use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Http\Controllers\WalletController;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\MovementTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletMovementControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $player;
    private Wallet $wallet;

    protected function setUp() : void
    {
        parent::setUp();

        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();

        $this->makeRole('admin');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->givePermissionTo('wallet.movements.view');
        $this->admin->givePermissionTo('wallet.movements.export');
        $this->admin->givePermissionTo('wallet.movements.manage');

        $this->player = User::factory()->create();
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);

        $this->wallet = Wallet::create([
            'user_id' => $this->player->id,
            'currency_id' => $currency->id,
            'balance' => 100.0,
            'bonus_balance' => 0,
            'status' => 'ACTIVE',
        ]);
    }

    public function test_admin_can_approve_pending_deposit() : void
    {
        $movement = $this->makePendingDeposit(50.0);

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.approve', $movement), [
                'admin_notes' => 'Revisión interna completada por tesorería',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', WalletMovement::STATUS_COMPLETED)
            ->assertJsonPath('data.admin_notes', 'Revisión interna completada por tesorería');

        $notification = Notification::where('user_id', $this->player->id)->latest()->firstOrFail();
        $this->assertStringNotContainsString('Revisión interna completada por tesorería', $notification->message);
        $this->assertArrayNotHasKey('admin_notes', $notification->data ?? []);

        $this->assertSame(150.0, (float) $this->wallet->fresh()->balance);
    }

    public function test_admin_can_reject_pending_deposit() : void
    {
        $movement = $this->makePendingDeposit(50.0);

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.reject', $movement), [
                'admin_notes' => 'Verificar comprobante en el extracto interno',
                'player_message' => 'Pago no recibido',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', WalletMovement::STATUS_REJECTED)
            ->assertJsonPath('data.admin_notes', 'Verificar comprobante en el extracto interno')
            ->assertJsonPath('data.player_message', 'Pago no recibido');

        $notification = Notification::where('user_id', $this->player->id)->latest()->firstOrFail();
        $this->assertStringContainsString('Pago no recibido', $notification->message);
        $this->assertStringNotContainsString('Verificar comprobante en el extracto interno', $notification->message);
        $this->assertSame('Pago no recibido', $notification->data['player_message'] ?? null);
        $this->assertArrayNotHasKey('admin_notes', $notification->data ?? []);

        // Un depósito rechazado nunca tocó el balance al crearse, y
        // rechazarlo tampoco debe moverlo.
        $this->assertSame(100.0, (float) $this->wallet->fresh()->balance);
    }

    public function test_admin_can_view_movements_index() : void
    {
        $this->actingAs($this->admin)
            ->get(route('wallet-movements.index'))
            ->assertOk();
    }

    public function test_admin_cannot_approve_a_movement_of_their_own_wallet() : void
    {
        $ownWallet = Wallet::create([
            'user_id' => $this->admin->id,
            'currency_id' => $this->wallet->currency_id,
            'balance' => 0,
            'bonus_balance' => 0,
            'status' => 'ACTIVE',
        ]);
        $own = WalletMovement::create([
            'wallet_id' => $ownWallet->id,
            'user_id' => $this->admin->id,
            'type' => WalletMovement::TYPE_DEPOSIT,
            'status' => WalletMovement::STATUS_PENDING,
            'amount' => 500.0,
            'balance_before' => 0,
            'balance_after' => 0,
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.approve', $own))
            ->assertForbidden()
            ->assertJsonPath('message', 'No puedes aprobar movimientos de tu propia billetera: debe hacerlo otro administrador.');

        $response = $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.bulk-approve'), ['ids' => [(string) $own->id]])
            ->assertOk();
        $response->assertJsonPath('updated', 0);

        $this->assertSame(WalletMovement::STATUS_PENDING, $own->fresh()->status);
        $this->assertSame(0.0, (float) $ownWallet->fresh()->balance);
    }

    public function test_approving_a_withdrawal_requires_the_payout_reference() : void
    {
        $movement = $this->makePendingWithdrawal(30.0);

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.approve', $movement))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payout_reference');
        $this->assertSame(WalletMovement::STATUS_PENDING, $movement->fresh()->status);

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.approve', $movement), ['payout_reference' => ' PM-0042 '])
            ->assertOk()
            ->assertJsonPath('data.status', WalletMovement::STATUS_COMPLETED);

        $this->assertSame('PM-0042', $movement->fresh()->reference_id);
        // El saldo ya se descontó al solicitar: aprobar no lo vuelve a tocar.
        $this->assertSame(100.0, (float) $this->wallet->fresh()->balance);
    }

    public function test_approving_an_already_completed_movement_fails() : void
    {
        $movement = $this->makePendingDeposit();
        $this->actingAs($this->admin)->postJson(route('wallet-movements.approve', $movement));

        // WalletMovementPolicy::approve() ya exige status===PENDING, así que
        // un segundo intento SECUENCIAL sobre el mismo movimiento (ya
        // COMPLETED) es rechazado por la Policy con 403 antes de llegar al
        // Service — nunca dispara approvalRequiresPendingStatus() (409),
        // que es la defensa de segunda línea para el caso de dos requests
        // CONCURRENTES pasando la Policy casi al mismo tiempo (cubierto en
        // WalletServiceTest::test_approve_deposit_twice_throws_...).
        $response = $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.approve', $movement->fresh()));

        $response->assertForbidden();
    }

    public function test_bulk_approve_processes_each_item_and_reports_missing_ids() : void
    {
        $first = $this->makePendingDeposit(10.0);
        $second = $this->makePendingDeposit(20.0);

        $response = $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.bulk-approve'), [
                'ids' => [(string) $first->id, (string) $second->id, '999999999999999999'],
            ])
            ->assertOk();

        $response->assertJsonPath('updated', 2);
        $this->assertCount(1, $response->json('skipped'));
        $this->assertSame('999999999999999999', $response->json('skipped.0.id'));

        $this->assertSame(130.0, (float) $this->wallet->fresh()->balance);
    }

    public function test_bulk_approve_skips_withdrawals() : void
    {
        $deposit = $this->makePendingDeposit(10.0);
        $withdrawal = $this->makePendingWithdrawal(30.0);

        $response = $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.bulk-approve'), [
                'ids' => [(string) $deposit->id, (string) $withdrawal->id],
            ])
            ->assertOk();

        $response->assertJsonPath('updated', 1);
        $this->assertSame((string) $withdrawal->id, $response->json('skipped.0.id'));
        $this->assertSame(WalletMovement::STATUS_PENDING, $withdrawal->fresh()->status);
    }

    public function test_bulk_reject_requires_a_reason() : void
    {
        $movement = $this->makePendingDeposit();

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.bulk-reject'), ['ids' => [(string) $movement->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('player_message');
    }

    public function test_csv_export_includes_related_user_data() : void
    {
        $this->makePendingDeposit();

        $response = $this->actingAs($this->admin)->get(route('wallet-movements.export'));
        $response->assertOk();

        $this->assertStringContainsString($this->player->email, $response->streamedContent());
    }

    public function test_manager_index_exposes_can_manage() : void
    {
        $this->actingAs($this->admin)->get(route('wallet-movements.index'))
            ->assertInertia(fn ($page) => $page->where('canManage', true));
    }

    public function test_non_admin_cannot_approve_movement() : void
    {
        $movement = $this->makePendingDeposit();

        $this->actingAs($this->player)
            ->postJson(route('wallet-movements.approve', $movement))
            ->assertForbidden();
    }

    public function test_non_admin_cannot_view_movements_index() : void
    {
        // MultiPermissionMiddleware redirige a dashboard (no 403) cuando el
        // request no pide JSON — es una ruta Inertia, no un endpoint JSON.
        $this->actingAs($this->player)
            ->get(route('wallet-movements.index'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_player_movement_detail_exposes_player_message_but_not_internal_notes() : void
    {
        $movement = $this->makePendingDeposit();
        $movement->update([
            'admin_notes' => 'Observación privada para tesorería',
            'player_message' => 'Pago no recibido en la cuenta destino',
        ]);

        $this->actingAs($this->player);
        $response = app(WalletController::class)->showMovement((string) $movement->id);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true)['data'];
        $this->assertSame('Pago no recibido en la cuenta destino', $data['player_message']);
        $this->assertArrayNotHasKey('admin_notes', $data);
        $this->assertStringNotContainsString('Observación privada para tesorería', json_encode($data));
    }

    public function test_reject_requires_a_reason() : void
    {
        $movement = $this->makePendingDeposit();

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.reject', $movement))
            ->assertStatus(422)
            ->assertJsonValidationErrors('player_message');

        $this->actingAs($this->admin)
            ->postJson(route('wallet-movements.reject', $movement), ['player_message' => 'no'])
            ->assertStatus(422);

        $this->assertSame(WalletMovement::STATUS_PENDING, $movement->fresh()->status);
    }

    public function test_search_matches_reference_and_movement_id_suffix() : void
    {
        $withRef = $this->makePendingDeposit();
        $withRef->update(['reference_id' => 'REF-778899']);
        $other = $this->makePendingDeposit();

        $byRef = $this->actingAs($this->admin)
            ->getJson(route('wallet-movements.fetch', ['search' => 'REF-7788']))
            ->assertOk()
            ->json('data');
        $this->assertSame([(string) $withRef->id], array_column($byRef, 'id'));

        $suffix = substr((string) $other->id, -8);
        $byId = $this->actingAs($this->admin)
            ->getJson(route('wallet-movements.fetch', ['search' => $suffix]))
            ->assertOk()
            ->json('data');
        $this->assertContains((string) $other->id, array_column($byId, 'id'));
    }

    public function test_stats_include_queue_sla() : void
    {
        $old = $this->makePendingDeposit();
        $old->forceFill(['created_at' => now()->subHours(30)])->save();
        $this->makePendingDeposit();

        $this->actingAs($this->admin)
            ->getJson(route('wallet-movements.stats'))
            ->assertOk()
            ->assertJsonPath('data.pending_count', 2)
            ->assertJsonPath('data.critical_pending_count', 1)
            ->assertJsonStructure(['data' => ['oldest_pending_at']]);
    }

    public function test_treasurer_can_approve_pending_deposit() : void
    {
        // Tesorería gestiona la cola de recargas/retiros (rol en
        // WalletMovementPolicy + wallet.movements.manage en la ruta).
        $this->makeRole('treasurer');
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $treasurer->givePermissionTo(['wallet.movements.view', 'wallet.movements.manage']);

        $movement = $this->makePendingDeposit(50.0);

        $this->actingAs($treasurer)
            ->postJson(route('wallet-movements.approve', $movement))
            ->assertOk()
            ->assertJsonPath('data.status', WalletMovement::STATUS_COMPLETED);

        $this->assertSame(150.0, (float) $this->wallet->fresh()->balance);
    }

    public function test_view_only_admin_can_list_but_cannot_mutate() : void
    {
        $viewer = $this->makeViewOnlyAdmin();
        $movement = $this->makePendingDeposit();

        $this->actingAs($viewer)->get(route('wallet-movements.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canManage', false));

        $this->actingAs($viewer)->postJson(route('wallet-movements.approve', $movement))->assertForbidden();
        $this->actingAs($viewer)->postJson(route('wallet-movements.reject', $movement), ['admin_notes' => 'Motivo válido'])->assertForbidden();
        $this->actingAs($viewer)->putJson(route('wallet-movements.assign', $movement))->assertForbidden();
        $this->actingAs($viewer)->postJson(route('wallet-movements.bulk-approve'), ['ids' => [(string) $movement->id]])->assertForbidden();

        $this->assertSame(WalletMovement::STATUS_PENDING, $movement->fresh()->status);
        $this->assertSame(100.0, (float) $this->wallet->fresh()->balance);
    }

    private function makePendingDeposit(float $amount = 50.0) : WalletMovement
    {
        return WalletMovement::create([
            'wallet_id' => $this->wallet->id,
            'user_id' => $this->player->id,
            'type' => WalletMovement::TYPE_DEPOSIT,
            'status' => WalletMovement::STATUS_PENDING,
            'amount' => $amount,
            'balance_before' => 100.0,
            'balance_after' => 100.0,
        ]);
    }

    private function makePendingWithdrawal(float $amount) : WalletMovement
    {
        return WalletMovement::create([
            'wallet_id' => $this->wallet->id,
            'user_id' => $this->player->id,
            'type' => WalletMovement::TYPE_WITHDRAWAL,
            'status' => WalletMovement::STATUS_PENDING,
            'amount' => $amount,
            'balance_before' => 100.0 + $amount,
            'balance_after' => 100.0,
        ]);
    }

    private function makeRole(string $name) : void
    {
        if (Role::where('name', $name)->where('guard_name', 'web')->exists()) {
            return;
        }

        $role = new Role(['name' => $name, 'guard_name' => 'web', 'prefix' => strtoupper($name), 'type' => 'web']);
        $role->id = Role::generateSnowflakeId();
        $role->save();
    }

    private function makeViewOnlyAdmin() : User
    {
        $viewer = User::factory()->create();
        $viewer->assignRole('admin');
        $viewer->givePermissionTo('wallet.movements.view');

        return $viewer;
    }
}
