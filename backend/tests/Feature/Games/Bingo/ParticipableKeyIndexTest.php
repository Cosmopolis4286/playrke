<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Models\Roles\Player\External\ExternalPlayerParticipation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Las consultas «¿qué jugador externo tiene este cartón?» corren en cada venta con la sala bloqueada.
 * Sin índice recorrían todas las participaciones de la plataforma (~940 ms con 200 000 filas).
 */
class ParticipableKeyIndexTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function the_generated_key_mirrors_the_json_id_and_is_the_one_the_index_serves() : void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $cardId = '812345678901234567';
        $now = now();

        ExternalPlayerParticipation::insert([[
            'id' => ExternalPlayerParticipation::generateSnowflakeId(),
            'external_player_id' => '1',
            'participable_type' => BingoCard::class,
            'participable_id' => json_encode($cardId),
            'created_at' => $now,
            'updated_at' => $now,
        ]]);

        $this->assertSame($cardId, DB::table('external_player_participations')->where('participable_key', $cardId)->value('participable_key'));
        $this->assertTrue(ExternalPlayerParticipation::where('participable_type', BingoCard::class)->where('participable_key', $cardId)->exists());

        $plan = DB::select('EXPLAIN SELECT external_player_id FROM external_player_participations WHERE participable_key = ?', [$cardId]);
        $this->assertSame('idx_participable_key', $plan[0]->key, 'La búsqueda por cartón debe usar el índice, no recorrer la tabla');

        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
