<?php

namespace Tests\Feature\Auth;

use App\Models\Country;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * El historial de un ExternalPlayer solo se vincula al registrarse con
 * PRUEBA DE POSESIÓN del enlace + teléfono coincidente. El teléfono solo
 * (no verificado) ya no basta: evitaba que alguien se registrara con el
 * número ajeno y absorbiera sus cartones.
 */
class RegisterExternalPlayerLinkTest extends TestCase
{
    use DatabaseTransactions;

    private Country $country;

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $this->country = Country::firstOrCreate(
            ['iso_code_3' => 'TCO'],
            ['name' => 'Test Country', 'iso_code_2' => 'TC', 'status' => 'ACTIVE'],
        );
    }

    protected function tearDown() : void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    /** @test */
    public function does_not_link_when_the_phone_differs_from_the_link_owner() : void
    {
        $origin = $this->makePlayer('+584121234567');
        $user = User::factory()->create(['country_id' => $this->country->id]);

        $this->link($user, $origin->link, '+584240000000');

        $this->assertNull($origin->fresh()->converted_user_id);
    }

    /** @test */
    public function does_not_link_with_an_unknown_link() : void
    {
        $origin = $this->makePlayer('+584121234567');
        $user = User::factory()->create(['country_id' => $this->country->id]);

        $this->link($user, 'not-a-real-link', '+584121234567');

        $this->assertNull($origin->fresh()->converted_user_id);
    }

    /** @test */
    public function links_history_with_the_link_and_matching_phone() : void
    {
        $origin = $this->makePlayer('+584121234567');
        $sibling = $this->makePlayer('+584121234567');
        $user = User::factory()->create(['country_id' => $this->country->id]);

        $this->link($user, $origin->link, '+58 412-1234567');

        $this->assertSame((string) $user->id, (string) $origin->fresh()->converted_user_id);
        $this->assertSame((string) $user->id, (string) $sibling->fresh()->converted_user_id);
    }

    /** @test */
    public function xp_for_linking_is_capped_per_seller_per_day_but_history_still_links() : void
    {
        $xp = \Mockery::mock(\App\Services\User\UserLevelService::class);
        $xp->shouldReceive('calculateXpReward')->andReturn(5);
        // 10 con XP; la 11.ª vinculación ya no suma.
        $xp->shouldReceive('addXpToUser')->times(10);
        $this->app->instance(\App\Services\User\UserLevelService::class, $xp);

        $seller = User::factory()->create(['country_id' => $this->country->id]);
        $lastOrigin = null;

        for ($i = 0; $i < 11; $i++) {
            $origin = $this->makePlayer('+58412' . str_pad((string) $i, 7, '0', STR_PAD_LEFT));
            $origin->update(['seller_user_id' => (string) $seller->id]);
            $user = User::factory()->create(['country_id' => $this->country->id]);

            $this->link($user, $origin->link, $origin->phone);
            $lastOrigin = $origin->fresh();
        }

        $this->assertNotNull($lastOrigin->converted_user_id);
    }

    private function link(User $user, string $link, string $phone) : void
    {
        $controller = app(\App\Http\Controllers\Auth\RegisteredUserController::class);
        $method = new ReflectionMethod($controller, 'linkExternalPlayerHistory');
        $method->setAccessible(true);
        $method->invoke($controller, $user, $link, $phone, (string) $this->country->id);
    }

    private function makePlayer(string $phone) : ExternalPlayer
    {
        $creator = User::factory()->create(['country_id' => $this->country->id]);

        return ExternalPlayer::create([
            'game_id' => \App\Models\Game::firstOrCreate(['name' => 'BINGO'], ['status' => 'ACTIVE'])->id,
            'room_id' => (string) random_int(1000, 999999),
            'creator_user_id' => (string) $creator->id,
            'seller_user_id' => (string) $creator->id,
            'room_user_id' => (string) random_int(1000, 999999),
            'link' => Str::random(28),
            'expiration_date' => now()->addDays(3),
            'country_id' => (string) $this->country->id,
            'currency_id' => '1',
            'first_name' => 'Test',
            'last_name' => 'Player',
            'phone' => $phone,
            'purchase_code_id' => '1',
            'status' => 'ACTIVE',
        ]);
    }
}
