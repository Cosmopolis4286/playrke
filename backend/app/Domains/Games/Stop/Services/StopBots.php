<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Models\Country;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Cuentas de los bots del modo práctica. Son usuarios reales de la base (las partidas los exigen) pero INACTIVOS,
 * con una contraseña aleatoria que nadie conoce: no pueden iniciar sesión. Se crean la primera vez que se necesitan.
 */
final class StopBots
{
    public const EMAIL_DOMAIN = 'stop-bots.invalid';

    /** @return list<User> */
    public function accounts(int $count) : array
    {
        $names = array_values((array) config('stop.practice.bot_names'));
        $count = max(1, min($count, count($names)));
        $bots = [];

        for ($i = 0; $i < $count; $i++) {
            $email = 'bot' . ($i + 1) . '@' . self::EMAIL_DOMAIN;
            $bots[] = User::query()->where('email', $email)->first() ?? $this->create($email, $names[$i]);
        }

        return $bots;
    }

    /** @return array{know: float, think: array{0: int, 1: int}, stop: float} */
    public function level(?string $level) : array
    {
        $levels = (array) config('stop.practice.levels');

        return $levels[$level] ?? $levels['normal'];
    }

    private function create(string $email, string $username) : User
    {
        $user = new User;
        $user->forceFill([
            'username' => $username,
            'first_name' => 'Bot',
            'last_name' => 'Stop',
            'email' => $email,
            'password' => Hash::make(Str::random(48)),
            'referral_code' => strtoupper(Str::random(10)),
            'country_id' => (Country::query()->value('id')),
            'status' => 'INACTIVE',
        ])->save();

        return $user;
    }
}
