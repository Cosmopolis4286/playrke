<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RedundantIndexesDroppedTest extends TestCase
{
    /** [tabla, índice que sobraba, índice que lo cubre y debe seguir existiendo] */
    private const DROPPED = [
        ['audits', 'audits_auditable_type_index', 'audits_auditable_type_created_at_index'],
        ['bingo_rooms', 'idx_uuid_code', 'bingo_rooms_uuid_code_unique'],
        ['bingo_draws', 'idx_bingo_draws_room_round', 'unique_chip_per_room_round'],
        ['commerces_currencies', 'idx_commerce_currency', 'PRIMARY'],
        ['sellers_currencies', 'idx_seller_currency', 'PRIMARY'],
        ['users', 'idx_referral_code', 'users_referral_code_unique'],
    ];

    #[Test]
    public function the_redundant_indexes_are_gone_and_the_ones_that_cover_them_remain() : void
    {
        foreach (self::DROPPED as [$table, $dropped, $covering]) {
            $this->assertFalse($this->hasIndex($table, $dropped), "$table.$dropped debería haberse borrado");
            $this->assertTrue($this->hasIndex($table, $covering), "$table.$covering debe seguir existiendo");
        }
    }

    #[Test]
    public function unique_constraints_were_not_touched() : void
    {
        $this->assertTrue($this->hasIndex('users', 'users_email_unique'));
        $this->assertTrue($this->hasIndex('bingo_card_refunds', 'unique_refund_per_card'));
    }

    private function hasIndex(string $table, string $index) : bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }
}
