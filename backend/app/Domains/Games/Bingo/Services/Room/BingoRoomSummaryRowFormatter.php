<?php

namespace App\Domains\Games\Bingo\Services\Room;

use App\Services\ExchangeRate\CurrencyExchangeRateService;

/**
 * Enriquece cada fila de la tabla "Salas" (Resumen de Bingo): banderas de permisos, y las columnas con HTML (código,
 * cartones, jugadores, monedas, premio y comercializadora). Extraído de BingoRoomContextService::resolveSummaryGameRooms.
 */
final class BingoRoomSummaryRowFormatter
{
    public function __construct(private readonly CurrencyExchangeRateService $currencyExchangeRate)
    {
    }

    /**
     * @param array<string, mixed>                                                                                          $row   fila ya armada por processCollectionTableData
     * @param mixed                                                                                                         $model BingoRoom de la fila (puede ser null)
     * @param array{authUserId: ?string, isAdmin: bool, isGlobalAdmin: bool, currencyMap: mixed, commercesByCreator: array} $ctx
     *
     * @return array<string, mixed>
     */
    public function enrich(array $row, $model, array $ctx) : array
    {
        $config = $model?->config;

        $row = $this->flags($row, $model, $config, $ctx['authUserId'], $ctx['isAdmin']);
        $row = $this->cardsColumn($row, $model, $config);
        $row = $this->playersColumn($row, $model, $config);
        $row = $this->codeColumn($row, $model);
        $row = $this->currenciesAndPrizeColumns($row, $model, $config, $ctx['currencyMap']);

        return $ctx['isGlobalAdmin'] ? $this->commerceColumn($row, $model, $ctx['commercesByCreator']) : $row;
    }

    private function cardsColumn(array $row, $model, $config) : array
    {
        // Campos meta numéricos crudos (además de las versiones _badge con HTML de abajo):
        // el frontend los usa para lógica de negocio (hasPlayers, disable-edit, etc.),
        // no solo para mostrarlos — deben sobrevivir aunque las columnas visuales cambien.
        $row['total_players'] = (int) ($model?->total_players ?? 0);
        $row['total_cards'] = (int) ($model?->total_cards ?? 0);

        // Formatear columna Cartones: con mínimo configurado, barra de progreso hacia
        // la cuota (verde al alcanzarla); sin mínimo, solo el número vendido. Si hay
        // cartones personalizados (BingoCardLot.has_custom_cards), se anota aparte.
        $cardsCount = $row['total_cards'];
        $minCards = $config?->min_cards_to_start;
        $cardsCountClass = $cardsCount === 0 ? ' room-cards-cell__count--zero' : '';

        $customCardsCount = (int) ($model?->cardLots
            ?->where('has_custom_cards', true)
            ->sum('card_count') ?? 0);

        $customCardsHtml = $customCardsCount > 0
            ? '<span class="room-cards-cell__custom" title="Cartones personalizados">'
                . '<i class="fas fa-pen"></i>' . $customCardsCount
                . '</span>'
            : '';

        if ($minCards !== null && $minCards > 0) {
            $pct = min(100, (int) round(($cardsCount / $minCards) * 100));
            $quotaMet = $cardsCount >= $minCards;
            $row['total_cards_badge'] = '<div class="room-cards-cell">'
                . '<div class="room-cards-cell__row">'
                . '<span class="room-cards-cell__count' . $cardsCountClass . '" title="Cartones vendidos"><i class="fas fa-clone"></i>' . $cardsCount . '</span>'
                . '<span class="room-cards-cell__quota' . ($quotaMet ? ' room-cards-cell__quota--met' : '') . '">/ ' . (int) $minCards . '</span>'
                . $customCardsHtml
                . '</div>'
                . '<div class="room-cards-cell__bar" title="' . $pct . '% de la cuota mínima">'
                . '<div class="room-cards-cell__bar-fill' . ($quotaMet ? ' room-cards-cell__bar-fill--met' : '') . '" style="width:' . $pct . '%"></div>'
                . '</div>'
                . '</div>';
        } else {
            $row['total_cards_badge'] = '<div class="room-cards-cell"><div class="room-cards-cell__row">'
                . '<span class="room-cards-cell__count' . $cardsCountClass . '" title="Cartones vendidos"><i class="fas fa-clone"></i>' . $cardsCount . '</span>'
                . $customCardsHtml
                . '</div></div>';
        }

        return $row;
    }

    private function codeColumn(array $row, $model) : array
    {
        // Columna "Código": código + fecha/hora de inicio (formato corto, sin segundos) apiladas.
        $startInfo = $model?->start_info;
        $startInfoShort = $startInfo && preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/', $startInfo, $m)
            ? "{$m[3]}/{$m[2]} {$m[4]}"
            : $startInfo;

        $row['code_start_badge'] = '<div class="room-code-cell">'
            . '<span class="room-code-cell__code">' . e($row['id'] ?? '') . '</span>'
            . '<span class="room-code-cell__date">' . e($startInfoShort ?? '') . '</span>'
            . '</div>';

        return $row;
    }

    private function commerceColumn(array $row, $model, array $commercesByCreator) : array
    {
        // Columna "Comercializadora" — solo admin/superadmin (ver $isGlobalAdmin
        // arriba). Antes esta pantalla no distinguía de qué comercio era cada
        // sala; un admin viendo todas las salas del sistema no tenía forma de
        // saberlo sin abrir el detalle. Una sala puede pertenecer a un Commerce
        // real, o haber sido creada directo por un admin/superadmin (sala de
        // sistema, sin comercio asociado — caso legítimo, se distingue con su
        // propio badge en vez de mostrarla como "desconocida").
        $creatorId = (string) ($model?->creator_user_id ?? '');
        $owner = $commercesByCreator[$creatorId] ?? null;

        $row['commerce_badge'] = match ($owner['type'] ?? null) {
            'commerce' => '<span class="room-commerce-pill">' . e($owner['name']) . '</span>',
            'admin' => '<span class="room-commerce-pill room-commerce-pill--admin">Admin: ' . e($owner['name']) . '</span>',
            default => '<span class="room-commerce-pill room-commerce-pill--unknown">—</span>',
        };
        // Campo meta crudo (no HTML) — usado por el filtro "Comercializadora"
        // client-side para la opción especial "Salas de sistema (admin)".
        $row['creator_owner_type'] = $owner['type'] ?? 'unknown';

        return $row;
    }

    private function currenciesAndPrizeColumns(array $row, $model, $config, $currencyMap) : array
    {
        $cardsCount = $row['total_cards'];

        // Columna "Moneda(s)": pills discretas (metadata de contexto, no el dato principal
        // de la columna) + badge con cartones vendidos en esa moneda (metrics_by_currency),
        // para comparar de un vistazo cuál moneda vendió más sin abrir "Detalles de Sala".
        $currencyIds = (array) ($config?->allowed_currencies ?? []);
        $metricsByCurrency = $model?->metrics_by_currency ?? [];

        $currencyPillsHtml = array_map(function($currencyId) use ($currencyMap, $metricsByCurrency) {
            $iso = $currencyMap[$currencyId] ?? $currencyId;
            $cardsSold = (int) ($metricsByCurrency[(string) $currencyId]['total_cards'] ?? 0);

            return '<span class="room-currency-pill">'
                . e($iso)
                . '<span class="room-currency-pill__count" title="Cartones vendidos en ' . e($iso) . '">' . $cardsSold . '</span>'
                . '</span>';
        }, $currencyIds);

        $row['config_allowed_currencies_badge'] = '<div class="room-currency-pills">' . implode('', $currencyPillsHtml) . '</div>';
        $row['currency_ids'] = $currencyIds;

        // Columna "Premio": una línea por moneda permitida en la sala.
        // Premios FIJOS (bingo_round_prizes.currency_id) se usan tal cual; si el bote es
        // porcentual/acumulativo (sin currency_id), se convierte prize_pool (base USD)
        // a cada moneda con la tasa activa. Sin tasa activa -> "—" en esa línea.
        $fixedPrizesByCurrency = $model?->rounds
            ?->flatMap(fn ($round) => $round->prizes)
            ->whereNotNull('currency_id')
            ->groupBy('currency_id')
            ->map(fn ($prizes) => $prizes->sum('prize_value')) ?? collect();

        // OJO: 'prize_pool' no está en $rowKeys (solo se seleccionó en `fields` de la
        // query), por lo que buildRow() nunca lo copiaba al array $row — esto hacía
        // que el bote mostrado fuera siempre 0.00 sin importar el prize_pool real de
        // la sala. Se lee directamente del modelo, igual que total_players/total_cards.
        $prizePoolUsd = (float) ($model?->prize_pool ?? 0);

        $prizeLines = [];
        $totalUsdApprox = 0.0;
        $hasUnconvertedLine = false;

        foreach ($currencyIds as $currencyId) {
            $iso = $currencyMap[$currencyId] ?? $currencyId;
            $currencyIdStr = (string) $currencyId;
            $amountClass = 'room-prize-cell__amount';
            $amountTitle = '';
            $amountUsd = null;

            if ($fixedPrizesByCurrency->has($currencyIdStr)) {
                $amount = (float) $fixedPrizesByCurrency->get($currencyIdStr);
                $amountText = number_format($amount, 2);

                // Premio FIJO: está en moneda local, se necesita la tasa para
                // aportar su equivalente en USD al total aproximado.
                try {
                    $rate = $this->currencyExchangeRate->getActiveRate($currencyId);
                    $amountUsd = $rate > 0 ? $amount / $rate : null;
                } catch (\App\Exceptions\Domain\ExchangeRate\ExchangeRateException) {
                    $amountUsd = null;
                }
            } else {
                try {
                    $rate = $this->currencyExchangeRate->getActiveRate($currencyId);
                    $amount = $prizePoolUsd * $rate;
                    $amountText = number_format($amount, 2);
                    $amountUsd = $prizePoolUsd;
                } catch (\App\Exceptions\Domain\ExchangeRate\ExchangeRateException) {
                    $amount = null;
                    $amountText = '—';
                    $amountClass .= ' room-prize-cell__amount--na';
                    $amountTitle = 'Sin tasa de cambio activa';
                }
            }

            // Bote en 0 con cartones ya vendidos: señal a revisar (no un dato neutro),
            // se marca visualmente sin alterar la cifra real.
            if ($amount !== null && $amount <= 0.0 && $cardsCount > 0) {
                $amountClass .= ' room-prize-cell__amount--zero';
                $amountTitle = 'Bote en 0 con cartones vendidos — revisar';
            }

            if ($amountUsd !== null) {
                $totalUsdApprox += $amountUsd;
            } else {
                $hasUnconvertedLine = true;
            }

            $prizeLines[] = '<div class="room-prize-cell__line">'
                . '<span class="room-prize-cell__currency">' . e($iso) . '</span>'
                . '<span class="' . $amountClass . '"' . ($amountTitle !== '' ? ' title="' . e($amountTitle) . '"' : '') . '>' . $amountText . '</span>'
                . '</div>';
        }

        // Total aproximado en USD: solo aporta cuando hay 2+ monedas (con 1 sola,
        // la línea ya es el total). Se marca "≈" y con "*" si alguna línea no pudo
        // convertirse (sin tasa activa), para no aparentar precisión que no existe.
        $totalLineHtml = '';
        if (count($currencyIds) > 1) {
            $totalTitle = $hasUnconvertedLine
                ? 'Aproximado: no incluye monedas sin tasa de cambio activa'
                : 'Total aproximado en USD';
            $totalLineHtml = '<div class="room-prize-cell__total" title="' . e($totalTitle) . '">'
                . '≈ $' . number_format($totalUsdApprox, 2) . ' USD' . ($hasUnconvertedLine ? '*' : '')
                . '</div>';
        }

        $row['prize_pool_badge'] = '<div class="room-prize-cell">' . implode('', $prizeLines) . $totalLineHtml . '</div>';

        return $row;
    }

    private function flags(array $row, $model, $config, ?string $authUserId, bool $isAdmin) : array
    {
        $row['unix_date'] = $config?->unix_date ?? null;
        $row['from_house'] = $config?->from_house ?? 'N';
        $row['status'] = $model?->status?->code ?? null;
        $row['start_mode'] = $config?->start_mode ?? 'SCHEDULED';

        // can_activate_now: sala MANUAL + ACTIVE + (creador o admin)
        $isManual = ($config?->start_mode ?? 'SCHEDULED') === 'MANUAL';
        $isActive = ($model?->status?->code ?? '') === 'ACTIVE';
        $isCreator = $authUserId && (string) $model?->creator_user_id === $authUserId;
        $row['can_activate_now'] = $isManual && $isActive && ($isCreator || $isAdmin);

        // Lista de invitados: solo salas VIP, gestionada por su creador o admin.
        $row['room_type_code'] = $config?->roomType?->code;
        $row['can_manage_invitations'] = $row['room_type_code'] === 'VIP' && ($isCreator || $isAdmin)
            && ! in_array($row['status'], ['FINISHED', 'CANCELLED'], true);

        // Sala En Vivo: consola del presentador (anfitrión, o creador si no hay; o admin).
        $presenterId = (string) ($config?->host_user_id ?: ($config?->creator_user_id ?: $model?->creator_user_id));
        $row['can_present'] = ($config?->draw_pacing ?? 'AUTO') === 'HOST'
            && ($isAdmin || ($authUserId && $presenterId === (string) $authUserId))
            && in_array($row['status'], ['ACTIVE', 'IN_PROGRESS'], true);

        // Quitar prefijo "Bote " del tipo de bote (ahorra espacio en la columna).
        // OJO: normalizeKey() convierte 'config.prizePoolType.label' a
        // 'config_prizepooltype_label' (minúsculas + guiones bajos) — buscar la key
        // con puntos literales aquí nunca coincidía y el prefijo nunca se quitaba.
        if (isset($row['config_prizepooltype_label'])) {
            $row['config_prizepooltype_label'] = preg_replace('/^Bote\s+/i', '', $row['config_prizepooltype_label']);
        }

        return $row;
    }

    private function playersColumn(array $row, $model, $config) : array
    {
        // Columna "Jugadores": jugadores + ganadores, con iconos para diferenciarlos
        // de un vistazo (persona vs. trofeo) — atenuados en 0 para no competir
        // visualmente con salas con actividad real. Si hay cupo configurado
        // (max_players), se anota "/N" y se marca en rojo al llenarse — mismo
        // criterio visual que la cuota mínima de cartones de arriba.
        $playersCount = $row['total_players'];
        $winnersCount = $model?->cardPrizes?->count() ?? 0;
        $maxPlayers = $config?->max_players;
        $roomIsFull = $maxPlayers !== null && $maxPlayers > 0 && $playersCount >= $maxPlayers;

        $playersQuotaHtml = ($maxPlayers !== null && $maxPlayers > 0)
            ? '<span class="room-players-cell__quota' . ($roomIsFull ? ' room-players-cell__quota--full' : '') . '">/ ' . (int) $maxPlayers . '</span>'
            : '';

        $row['total_players_badge'] = '<div class="room-players-cell">'
            . '<span class="room-players-cell__stat' . ($playersCount === 0 ? ' room-players-cell__stat--zero' : '') . ($roomIsFull ? ' room-players-cell__stat--full' : '') . '" title="Jugadores">'
            . '<i class="fas fa-user"></i>' . $playersCount
            . '</span>'
            . $playersQuotaHtml
            . '<span class="room-players-cell__stat' . ($winnersCount === 0 ? ' room-players-cell__stat--zero' : '') . '" title="Ganadores">'
            . '<i class="fas fa-trophy"></i>' . $winnersCount
            . '</span>'
            . '</div>';

        return $row;
    }
}
