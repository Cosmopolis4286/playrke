<?php

namespace App\Domains\Games\Trivia\Services;

use Illuminate\Support\Facades\DB;

/**
 * Datos de la sala de espera de Trivia: jugadores inscritos (desde la BD, no Redis), costo de entrada con la billetera
 * del usuario y equipos. Extraído de TriviaGameController::waitingRoom.
 */
final class TriviaWaitingRoomPresenter
{
    public function __construct(private readonly RoomService $roomService, private readonly TriviaRoomRules $rules)
    {
    }

    /**
     * @return array{redirect: string}|array{props: array<string, mixed>}
     */
    public function present(string $code, $user) : array
    {
        $room = \App\Domains\Games\Trivia\Models\TriviaRoom::with('teams')
            ->where('code', $code)
            ->whereIn('status', ['waiting', 'playing'])
            ->firstOrFail();

        $roomId = (string) $room->id;
        $roomDto = $this->roomService->getRoom($roomId);

        $initialPlayers = $this->initialPlayers($roomId, $roomDto->code);

        // Detectar si el usuario ya está inscrito
        $alreadyJoined = collect($initialPlayers)->contains('id', (string) $user->id);

        // Llegó tarde (o recargó) con la partida ya empezada: directo al juego.
        if ($alreadyJoined && $room->status === 'playing' && ($gameId = $this->activeGameId($roomId))) {
            return ['redirect' => '/trivia/play/' . $gameId];
        }

        ['displayEntryFee' => $displayEntryFee, 'entryCurrencySymbol' => $entryCurrencySymbol, 'userWallet' => $userWallet] = $this->entryAndWallet($room, $user);

        return ['props' => [
            'room' => [
                'id' => (string) $roomDto->roomId,
                'code' => $room->code,
                'visibility' => $room->visibility ?? 'public',
                'title' => $roomDto->title,
                'description' => $room->description,
                'category' => $room->category ?? null,
                'hostId' => $roomDto->hostId,
                'status' => $roomDto->status,
                'maxPlayers' => $roomDto->maxPlayers,
                // Jugadores necesarios para iniciar (sin contar al anfitrión); 1 si no hay mínimo especial.
                'minPlayers' => $this->rules->minPlayers($room),
                'currentPlayers' => count($initialPlayers),
                'questionCount' => $room->question_count,
                'timePerQuestion' => $room->time_per_question,
                'entryFee' => $displayEntryFee,
                'entryCurrencyId' => $room->entry_currency_id,
                'entryCurrencySymbol' => $entryCurrencySymbol,
                'feeByCurrency' => $room->fee_by_currency ?: null,
                'prizeAmount' => $room->prize_amount ? (float) $room->prize_amount : null,
                'prizeCurrencyId' => $room->prize_currency_id,
                'prizeType' => $room->prize_type,
                'scheduledAt' => $room->scheduled_at?->toISOString(),
                'createdAt' => $room->created_at->toISOString(),
                'updatedAt' => $room->updated_at->toISOString(),
            ],
            'teams' => $this->teams($room),
            'gameMode' => strtolower($room->gameModeCode() ?? 'free_for_all'),
            'initialPlayers' => $initialPlayers,
            'alreadyJoined' => $alreadyJoined,
            'currentUserId' => (string) $user->id,
            'userWallet' => $userWallet,
        ]];
    }

    /** Partida en curso de la sala, si la hay. */
    private function activeGameId(string $roomId) : ?string
    {
        $gameId = \App\Domains\Games\Trivia\Models\TriviaGame::where('room_id', $roomId)
            ->whereIn('status', ['playing', 'paused'])
            ->latest('started_at')
            ->value('id');

        return $gameId !== null ? (string) $gameId : null;
    }

    /** @return array{displayEntryFee: ?float, entryCurrencySymbol: ?string, userWallet: ?array} */
    private function entryAndWallet($room, $user) : array
    {
        // ── Resolver monedas de entrada y wallets del usuario ────────────────
        // fee_by_currency = { currency_id => amount, ... } (multidivisa)
        // Fallback: entry_currency_id / entry_fee (legado, una sola moneda)
        $entryCurrencySymbol = null;
        $userWallet = null;
        $displayEntryFee = $room->entry_fee ? (float) $room->entry_fee : null;
        $feeByCurrency = $room->fee_by_currency; // array|null (cast en el modelo)

        // Recopilar todos los currency_ids relevantes para la sala
        $feeCurrencyIds = [];
        if (! empty($feeByCurrency) && is_array($feeByCurrency)) {
            $feeCurrencyIds = array_keys($feeByCurrency);
        } elseif ($room->entry_currency_id) {
            $feeCurrencyIds = [(string) $room->entry_currency_id];
        }

        // Cargar símbolos de moneda (cacheados 5 min, ver Currency::symbolsByIds)
        // y wallets del usuario en una sola pasada.
        $currencySymbols = [];
        $walletsByCurrency = [];
        if (! empty($feeCurrencyIds)) {
            $feeCurrencyIds = array_map('strval', $feeCurrencyIds);

            $currencySymbols = \App\Models\Currency::symbolsByIds($feeCurrencyIds);

            $userWallets = $user->wallets()
                ->whereIn('currency_id', $feeCurrencyIds)
                ->with('currency')
                ->get();

            foreach ($userWallets as $w) {
                $walletsByCurrency[(string) $w->currency_id] = $w;
            }
        }

        // Construir entryCurrencySymbol (primera moneda o la única)
        if (! empty($feeCurrencyIds)) {
            $firstId = $feeCurrencyIds[0];
            $entryCurrencySymbol = $currencySymbols[$firstId]
                ?? $walletsByCurrency[$firstId]?->currency?->symbol
                ?? null;
        }

        // Construir userWallet: para multidivisa se expone la primera wallet
        // que el usuario tiene; el frontend mostrará todas cuando haya varias.
        if (! empty($feeCurrencyIds)) {
            // Intentar encontrar cualquier wallet del usuario para estas monedas
            $matchedWallet = null;
            $matchedCurrency = null;
            foreach ($feeCurrencyIds as $cid) {
                if (isset($walletsByCurrency[$cid])) {
                    $matchedWallet = $walletsByCurrency[$cid];
                    $matchedCurrency = $cid;

                    break;
                }
            }

            $entryCurrencySymbol = $currencySymbols[$feeCurrencyIds[0]] ?? $entryCurrencySymbol;

            $userWallet = [
                'balance' => $matchedWallet ? (float) $matchedWallet->balance : 0.0,
                'symbol' => $matchedWallet?->currency?->symbol
                                ?? $currencySymbols[$matchedCurrency ?? $feeCurrencyIds[0]]
                                ?? '',
                'currencyId' => $matchedCurrency ?? $feeCurrencyIds[0],
                'found' => $matchedWallet !== null,
                // Wallets por moneda para que el frontend muestre el balance correcto
                // cuando la sala acepta múltiples monedas.
                'byCurrency' => collect($feeCurrencyIds)->mapWithKeys(function($cid) use ($walletsByCurrency, $currencySymbols, $feeByCurrency, $room) {
                    $w = $walletsByCurrency[$cid] ?? null;
                    $sym = $w?->currency?->symbol ?? $currencySymbols[$cid] ?? '';
                    $fee = $feeByCurrency ? (float) ($feeByCurrency[$cid] ?? 0) : (float) ($room->entry_fee ?? 0);

                    return [$cid => [
                        'balance' => $w ? (float) $w->balance : 0.0,
                        'symbol' => $sym,
                        'fee' => $fee,
                        'found' => $w !== null,
                    ]];
                })->all(),
            ];
        } else {
            // Sala sin moneda específica configurada: si tiene un costo base
            // (entry_fee / entry_fee_usd), se muestra convertido a la moneda
            // de la wallet activa del jugador (igual que en Bingo).
            $baseFeeUsd = (float) ($room->entry_fee_usd ?: $room->entry_fee ?? 0);

            if ($baseFeeUsd > 0) {
                $wallet = $user->wallets()
                    ->where('status', 'ACTIVE')
                    ->with('currency')
                    ->orderByDesc('balance')
                    ->first();

                if ($wallet) {
                    $exchangeRate = (float) \App\Models\ExchangeRate::where('currency_id', (string) $wallet->currency_id)
                        ->where('status', 'ACTIVE')
                        ->orderByDesc('created_at')
                        ->value('amount') ?: 1.0;

                    $convertedFee = round($baseFeeUsd * $exchangeRate, 2);

                    $entryCurrencySymbol = $wallet->currency?->symbol ?? '';
                    $displayEntryFee = $convertedFee;

                    $userWallet = [
                        'balance' => (float) $wallet->balance,
                        'symbol' => $wallet->currency?->symbol ?? '',
                        'currencyId' => (string) $wallet->currency_id,
                        'found' => true,
                    ];
                } else {
                    $userWallet = [
                        'balance' => 0.0,
                        'symbol' => '',
                        'currencyId' => null,
                        'found' => false,
                    ];
                }
            }
        }

        return ['displayEntryFee' => $displayEntryFee, 'entryCurrencySymbol' => $entryCurrencySymbol, 'userWallet' => $userWallet];
    }

    /** Jugadores desde trivia_participants (fuente de verdad — no Redis). */
    private function initialPlayers(string $roomId, string $roomCode) : array
    {
        // ── Jugadores desde trivia_participants (fuente de verdad — no Redis) ──
        $participants = DB::connection('pgsql_trivia')
            ->table('trivia_participants')
            ->where('room_id', $roomId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['abandoned'])
            ->orderBy('registered_at')
            ->select('user_id', 'team_id', 'status', 'registered_at')
            ->get();

        $userIds = $participants->pluck('user_id')->all();
        $names = $userIds
            ? DB::table('users')
                ->whereIn('id', $userIds)
                ->select('id', DB::raw(TriviaPlayerName::sql() . ' as display_name'))
                ->get()->pluck('display_name', 'id')->all()
            : [];

        $initialPlayers = $participants->map(fn ($p) => [
            'id' => $p->user_id,
            'name' => $names[$p->user_id] ?? 'Jugador',
            'roomCode' => $roomCode,
            'joinedAt' => $p->registered_at
                ? \Carbon\Carbon::parse($p->registered_at)->toISOString()
                : null,
            'teamId' => $p->team_id,
        ])->values()->all();

        return $initialPlayers;
    }

    private function teams($room) : ?array
    {
        // ── Preparar datos de equipos si aplica ────────────────────────────────
        $teams = null;
        if ($room->usesTeams() && $room->teams) {
            $teams = $room->teams->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'color' => $t->color,
                'icon' => $t->icon,
                'maxPlayers' => $t->max_players,
                'currentPlayers' => $t->current_players,
            ])->toArray();
        }

        return $teams;
    }
}
