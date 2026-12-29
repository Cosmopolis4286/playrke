<?php

namespace Database\Seeders;

use App\Models\Achievement;
use Illuminate\Database\Seeder;

/**
 * Logros propios de Stop (tipo 'custom', se evalúan en AchievementService::checkCustomRequirement con los datos que informa
 * StopRewardsService). Idempotente por código: se puede volver a correr sin duplicar ni pisar el progreso de nadie.
 *
 *   php artisan db:seed --class=StopAchievementSeeder
 */
class StopAchievementSeeder extends Seeder
{
    public function run() : void
    {
        $achievements = [
            ['code' => 'stop_champion', 'name' => 'Campeón de Stop', 'description' => 'Gana tu primera partida de Stop', 'icon' => 'trophy.svg', 'badge_color' => 'gold', 'xp_reward' => 100, 'sort_order' => 30],
            ['code' => 'stop_king', 'name' => 'Rey del Stop', 'description' => 'Gana 5 partidas de Stop', 'icon' => 'crown.svg', 'badge_color' => 'purple', 'xp_reward' => 300, 'sort_order' => 31],
            ['code' => 'stop_legend', 'name' => 'Leyenda del Stop', 'description' => 'Gana 25 partidas de Stop', 'icon' => 'star.svg', 'badge_color' => 'orange', 'xp_reward' => 800, 'sort_order' => 32],
            ['code' => 'stop_quick_finger', 'name' => 'Dedo rápido', 'description' => 'Pulsa ¡STOP! 10 veces en partidas de Stop', 'icon' => 'gamepad.svg', 'badge_color' => 'blue', 'xp_reward' => 150, 'sort_order' => 33],
            ['code' => 'stop_perfect_game', 'name' => 'Partida perfecta', 'description' => 'Completa una partida de Stop con todas tus respuestas válidas', 'icon' => 'clover.svg', 'badge_color' => 'green', 'xp_reward' => 250, 'sort_order' => 34],
        ];

        foreach ($achievements as $achievement) {
            Achievement::updateOrCreate(['code' => $achievement['code']], $achievement + [
                'requirements' => ['type' => 'custom', 'target' => 1],
                'category' => 'games',
                'is_active' => true,
                'is_hidden' => false,
            ]);
        }
    }
}
