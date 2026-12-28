<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;

/** Progreso de los jugadores hacia el patrón (cuántas fichas les faltan) y su emisión anonimizada. Extraído de BingoDrawService. */
final class BingoPlayerProgressService
{
    public function __construct(private readonly BingoActiveCards $activeCards)
    {
    }

    public function broadcastPlayersProgress(BingoRoom $room, array $patternPositions, array $drawnNumbers) : void
    {
        $players = $this->computePlayersProgress($room, $patternPositions, $drawnNumbers);
        if (! empty($players)) {
            broadcast(new \App\Domains\Games\Bingo\Events\BingoPlayersProgress((int) $room->id, $players));
        }
    }

    /**
     * Calcula el progreso de cada jugador (fichas faltantes para el patrón activo).
     * Público para que otros servicios (ej. BingoGameService::getDrawState) puedan
     * incluirlo en la respuesta de resync sin duplicar la lógica.
     *
     * @return array<int, array{user_id: int, user_name: string, missing: int}>
     */
    public function computePlayersProgress(BingoRoom $room, array $patternPositions, array $drawnNumbers) : array
    {
        if (empty($patternPositions)) {
            return [];
        }

        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;
        $hasFreeCell = BingoVariant::hasFreeCell($variant);
        $drawnSet = array_flip($drawnNumbers);
        $cards = $this->activeCards->get($room, ['roomUser.user']);
        $playerBest = [];

        foreach ($cards as $card) {
            $matrix = $card->card_numbers ?? [];
            $missing = 0;

            foreach ($patternPositions as $cell) {
                $num = $matrix[$cell['col']][$cell['row']] ?? null;
                if ($cell['free'] || ($hasFreeCell && $num === null)) {
                    continue;
                }
                if ($num === null || ! isset($drawnSet[$num])) {
                    $missing++;
                }
            }

            $userId = $card->roomUser?->user_id ?? $card->creator_user_id;
            if (! $userId) {
                continue;
            }

            $userId = (int) $userId;
            $rawName = $card->roomUser?->user?->name ?? '';
            $userName = $rawName !== '' ? $this->maskName($rawName) : ('Jugador #' . substr((string) $userId, -4));

            if (! isset($playerBest[$userId]) || $missing < $playerBest[$userId]['missing']) {
                $playerBest[$userId] = ['user_name' => $userName, 'missing' => $missing];
            }
        }

        if (empty($playerBest)) {
            return [];
        }

        $players = [];
        foreach ($playerBest as $userId => $info) {
            $players[] = ['user_id' => $userId, 'user_name' => $info['user_name'], 'missing' => $info['missing']];
        }
        // Empates en bolas faltantes deben conservar un orden estable entre emisiones.
        usort($players, fn ($a, $b) => ($a['missing'] <=> $b['missing']) ?: ($a['user_id'] <=> $b['user_id']));

        return $players;
    }

    /**
     * Resuelve el monto del premio (USD y moneda local) para un cartón ganador.
     *
     * Si la ronda es de tipo FIXED y existe un valor configurado por moneda
     * (`bingo_round_prizes`) para la moneda del cartón, se usa ese valor
     * (en moneda local), derivando el equivalente en USD mediante la tasa activa.
     * En cualquier otro caso, se usa el bote de la sala (`prize_pool`, en USD).
     */
    public function maskName(string $name) : string
    {
        $parts = preg_split('/\s+/', trim($name));
        $first = $parts[0] ?? '';
        $visible = mb_substr($first, 0, 4);

        return $visible . str_repeat('*', max(0, mb_strlen($first) - 4))
            . (isset($parts[1]) ? ' ' . mb_substr($parts[1], 0, 1) . '.' : '');
    }
}
