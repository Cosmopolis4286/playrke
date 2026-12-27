<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Índices que otro índice ya cubre: un índice sobre (a) sobra si existe uno sobre (a, b) o una clave única sobre (a).
 * Cada uno cuesta espacio y trabajo en cada INSERT/UPDATE sin aportar lecturas. La lista sale de
 * `php artisan db:index-report` (sys.schema_redundant_indexes) y es estructural: no depende del tráfico.
 *
 * Seguridad:
 *  - Solo se borra si el índice que lo cubre existe en esa tabla (si no, se conserva).
 *  - Las claves foráneas siguen teniendo índice: el que las cubre empieza por las mismas columnas.
 *  - Ninguno es único, así que no se pierde ninguna garantía de datos.
 *  - Ninguna consulta de la aplicación nombra estos índices (no hay forceIndex/useIndex).
 *  - DROP INDEX en MySQL 8 es en línea (solo metadatos), sin copiar la tabla.
 *
 * Se deja fuera users.idx_email_status (email, status): lo cubre la clave única de email, pero es MÁS ancho, no un prefijo.
 *
 * Formato: tabla => [nombre del índice => [columnas, [índices que lo cubren]]]
 */
return new class extends Migration
{
    public function down() : void
    {
        foreach ($this->redundant() as $table => $indexes) {
            foreach ($indexes as $name => [$columns, $coveredBy]) {
                if (Schema::hasTable($table) && ! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
                }
            }
        }
    }

    public function up() : void
    {
        foreach ($this->redundant() as $table => $indexes) {
            foreach ($indexes as $name => [$columns, $coveredBy]) {
                if (! Schema::hasTable($table) || ! Schema::hasIndex($table, $name)) {
                    continue;
                }

                $covered = array_filter($coveredBy, fn (string $other) => Schema::hasIndex($table, $other));
                if ($covered === []) {
                    continue;
                }

                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }

    /** @return array<string, array<string, array{0: list<string>, 1: list<string>}>> */
    private function redundant() : array
    {
        return [
            'audits' => [
                'audits_actor_type_index' => [['actor_type'], ['audits_actor_type_event_index']],
                'audits_auditable_type_index' => [['auditable_type'], ['audits_auditable_type_created_at_index']],
            ],
            'bingo_card_patterns' => [
                'idx_bingo_card_patterns_card' => [['card_id'], ['idx_bingo_card_patterns_card_status', 'bingo_card_pattern_round_unique']],
            ],
            'bingo_card_prize_payments' => [
                'idx_bingo_card_prize_payments_reference' => [['transaction_reference'], ['bingo_card_prize_payments_transaction_reference_unique']],
            ],
            'bingo_card_prizes' => [
                'idx_bingo_card_prizes_verification' => [['verification_code'], ['bingo_card_prizes_verification_code_unique']],
            ],
            'bingo_card_refunds' => [
                'idx_bingo_card_refunds_card' => [['card_id'], ['unique_refund_per_card']],
                'idx_bingo_card_refunds_reference' => [['refund_reference'], ['bingo_card_refunds_refund_reference_unique']],
            ],
            'bingo_card_validations' => [
                'idx_bingo_card_validations_card' => [['card_id'], ['idx_bingo_card_validations_card_status', 'unique_card_round_pattern_validation']],
                'idx_bingo_card_validations_round' => [['round_id'], ['idx_bingo_card_validations_round_status']],
            ],
            'bingo_draws' => [
                'idx_bingo_draws_room_round' => [['room_id', 'round_id'], ['unique_chip_per_room_round', 'idx_bingo_draws_room_round_status']],
            ],
            'bingo_draws_code' => [
                'idx_bingo_draws_code_room_round' => [['room_id', 'round_id'], ['unique_num_per_room_round', 'unique_sym_per_room_round']],
            ],
            'bingo_patterns' => [
                'idx_bingo_patterns_user' => [['user_id'], ['idx_bingo_patterns_user_numid']],
            ],
            'bingo_room_bingo_patterns' => [
                'idx_bingo_room_patterns_config' => [['bingo_room_config_id'], ['bingo_room_config_pattern_unique']],
            ],
            'bingo_rooms' => [
                'idx_uuid_code' => [['uuid_code'], ['bingo_rooms_uuid_code_unique']],
            ],
            'bingo_round_draws' => [
                'idx_bingo_round_draws_round' => [['round_id'], ['unique_round_draw', 'idx_bingo_round_draws_round_order']],
            ],
            'commerces_currencies' => [
                'idx_commerce_currency' => [['commerce_id', 'currency_id'], ['primary']],
            ],
            'customers' => [
                'customers_status_index' => [['status'], ['idx_customer_status_country']],
            ],
            'customers_games' => [
                'idx_customer_games' => [['customer_id'], ['uk_customer_customer_game_id', 'uk_customer_game']],
            ],
            'dashboard_widget_visibilities' => [
                'dashboard_widget_visibilities_item_key_index' => [['item_key'], ['dashboard_widget_visibilities_item_key_role_id_unique']],
            ],
            'external_players' => [
                'idx_link' => [['link'], ['external_players_link_unique']],
            ],
            'game_sessions' => [
                'game_sessions_game_index' => [['game'], ['game_sessions_game_status_index']],
            ],
            'kyc_documents' => [
                'kyc_documents_status_index' => [['status'], ['idx_kyc_documents_status']],
            ],
            'movement_types' => [
                'movement_types_status_index' => [['status'], ['movement_types_status_is_credit_index']],
            ],
            'sellers_currencies' => [
                'idx_seller_currency' => [['seller_id', 'currency_id'], ['primary']],
            ],
            'sellers_room_limits' => [
                'idx_seller_room_limit_game_room' => [['game_id', 'room_id'], ['unique_seller_room_limit']],
            ],
            'sidebar_menu_visibilities' => [
                'sidebar_menu_visibilities_item_key_index' => [['item_key'], ['sidebar_menu_visibilities_item_key_role_id_unique']],
            ],
            'system_logs' => [
                'system_logs_level_index' => [['level'], ['system_logs_level_last_seen_at_index']],
            ],
            'user_specific_permission_grants' => [
                'uspg_user_id_index' => [['user_id'], ['uspg_user_permission_revoked_unique']],
            ],
            'users' => [
                'idx_referral_code' => [['referral_code'], ['users_referral_code_unique']],
            ],
        ];
    }
};
