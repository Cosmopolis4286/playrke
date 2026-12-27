<?php

namespace Tests\Unit\Services;

use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Domains\Wallet\Services\WalletBalanceReconciliationService;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\User;
use Database\Seeders\MovementTypeSeeder;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletBalanceReconciliationServiceTest extends TestCase
{
    use RefreshDatabase;

    private WalletBalanceReconciliationService $service;

    protected function setUp() : void
    {
        parent::setUp();

        $this->service = app(WalletBalanceReconciliationService::class);

        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();
    }

    public function test_deposit_approved_after_later_movements_is_not_drifted() : void
    {
        // Depósito pedido ayer (saldo 100), compra hace una hora (saldo 100 →
        // 100: el depósito todavía no se acreditaba) y aprobación ahora (130).
        // El último por id es la compra; el último balance escrito, el depósito.
        $wallet = $this->makeWallet(130.0);
        $deposit = $this->makeMovement($wallet, balanceAfter: 100.0, createdAt: now()->subDay());
        $this->makeMovement($wallet, balanceAfter: 100.0, createdAt: now()->subHour());
        $deposit->forceFill(['balance_after' => 130.0, 'processed_at' => now()])->save();

        $this->assertCount(0, $this->service->findDrifted());
    }

    public function test_only_the_most_recent_movement_is_compared() : void
    {
        $wallet = $this->makeWallet(120.0);
        // Movimiento más antiguo con balance_after distinto — no debe
        // usarse para la comparación, solo el más reciente.
        $this->makeMovement($wallet, balanceAfter: 50.0, createdAt: now()->subDay());
        $this->makeMovement($wallet, balanceAfter: 120.0, createdAt: now());

        $drifted = $this->service->findDrifted();

        $this->assertCount(0, $drifted);
    }

    public function test_reconcile_and_alert_notifies_approvers_and_returns_drifted_count() : void
    {
        $approver = User::factory()->create();
        $approver->givePermissionTo('wallet.movements.manage');

        $wallet = $this->makeWallet(150.0);
        $this->makeMovement($wallet, balanceAfter: 100.0);

        $count = $this->service->reconcileAndAlert();

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $approver->id,
            'type' => 'SYSTEM',
        ]);
    }

    public function test_reconcile_and_alert_returns_zero_when_nothing_drifted() : void
    {
        $wallet = $this->makeWallet(100.0);
        $this->makeMovement($wallet, balanceAfter: 100.0);

        $count = $this->service->reconcileAndAlert();

        $this->assertSame(0, $count);
    }

    public function test_the_command_runs_the_full_sweep_once_a_day_and_incremental_otherwise() : void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $stale = $this->makeWallet(150.0);
        $this->makeMovement($stale, balanceAfter: 100.0, createdAt: now()->subHours(5));
        Wallet::query()->whereKey($stale->id)->update(['updated_at' => now()->subHours(5)]);

        // Primera del día: barrido completo, ve el descuadre antiguo.
        $this->artisan('wallet:reconcile-balances')->expectsOutputToContain('1 wallet(s) con drift')->assertSuccessful();
        // Siguientes: incremental, ya no lo ve (lo repetirá el barrido de mañana o --full).
        $this->artisan('wallet:reconcile-balances')->expectsOutputToContain('Sin drift detectado')->assertSuccessful();
        $this->artisan('wallet:reconcile-balances', ['--full' => true])->expectsOutputToContain('1 wallet(s) con drift')->assertSuccessful();
    }

    public function test_the_incremental_check_only_looks_at_wallets_that_moved_recently() : void
    {
        // Descuadre antiguo en una wallet que nadie toca desde hace horas: lo ve el barrido completo, no el incremental.
        $stale = $this->makeWallet(150.0);
        $this->makeMovement($stale, balanceAfter: 100.0, createdAt: now()->subHours(5));
        Wallet::query()->whereKey($stale->id)->update(['updated_at' => now()->subHours(5)]);

        // Descuadre reciente: lo ven los dos.
        $recent = $this->makeWallet(90.0);
        $this->makeMovement($recent, balanceAfter: 40.0, createdAt: now()->subMinutes(5));

        // Wallet cuadrada con movimiento reciente: no es descuadre.
        $fine = $this->makeWallet(10.0);
        $this->makeMovement($fine, balanceAfter: 10.0, createdAt: now());

        $this->assertEqualsCanonicalizing([(string) $stale->id, (string) $recent->id], $this->service->findDrifted()->pluck('wallet_id')->all());
        $this->assertSame([(string) $recent->id], $this->service->findDrifted(now()->subHour())->pluck('wallet_id')->all());
    }

    public function test_the_incremental_check_with_nothing_recent_returns_empty() : void
    {
        $this->assertCount(0, $this->service->findDrifted(now()->subHour()));
    }

    public function test_wallet_matching_last_movement_balance_after_is_not_drifted() : void
    {
        $wallet = $this->makeWallet(100.0);
        $this->makeMovement($wallet, balanceAfter: 100.0);

        $drifted = $this->service->findDrifted();

        $this->assertCount(0, $drifted);
    }

    public function test_wallet_with_mismatched_balance_is_reported_as_drifted() : void
    {
        $wallet = $this->makeWallet(150.0);
        $this->makeMovement($wallet, balanceAfter: 100.0);

        $drifted = $this->service->findDrifted();

        $this->assertCount(1, $drifted);
        $this->assertSame((string) $wallet->id, $drifted->first()['wallet_id']);
        $this->assertSame(150.0, $drifted->first()['wallet_balance']);
        $this->assertSame(100.0, $drifted->first()['expected_balance']);
    }

    public function test_wallet_with_no_movements_is_not_reported_as_drifted() : void
    {
        $this->makeWallet(100.0);

        $drifted = $this->service->findDrifted();

        $this->assertCount(0, $drifted);
    }

    public function test_withdrawal_approved_later_keeps_its_creation_snapshot() : void
    {
        // Retiro pedido ayer (saldo ya descontado: 50), compra hace una hora
        // (40) y aprobación del retiro ahora: aprobarlo no reescribe
        // balance_after, así que la foto vigente es la de la compra.
        $wallet = $this->makeWallet(40.0);
        $withdrawal = $this->makeMovement($wallet, balanceAfter: 50.0, createdAt: now()->subDay());
        $withdrawal->forceFill(['type' => WalletMovement::TYPE_WITHDRAWAL])->save();
        $this->makeMovement($wallet, balanceAfter: 40.0, createdAt: now()->subHour());
        $withdrawal->forceFill(['processed_at' => now()])->save();

        $this->assertCount(0, $this->service->findDrifted());
    }

    private function makeMovement(Wallet $wallet, float $balanceAfter, ?DateTimeInterface $createdAt = null) : WalletMovement
    {
        $movement = WalletMovement::create([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'type' => WalletMovement::TYPE_DEPOSIT,
            'status' => WalletMovement::STATUS_COMPLETED,
            'amount' => 10,
            'balance_before' => 0,
            'balance_after' => $balanceAfter,
        ]);

        if ($createdAt) {
            $movement->created_at = $createdAt;
            $movement->save();
        }

        return $movement;
    }

    private function makeWallet(float $balance) : Wallet
    {
        $user = User::factory()->create();
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);

        return Wallet::create([
            'user_id' => $user->id,
            'currency_id' => $currency->id,
            'balance' => $balance,
            'bonus_balance' => 0,
            'status' => 'ACTIVE',
        ]);
    }
}
