<?php

namespace App\Http\Controllers;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Game\BingoGameService;
use App\Domains\Games\Bingo\Services\Game\BingoWinnerDetectionService;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Services\Roles\Player\External\ExternalPlayerClaimVerifier;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Vista de juego PÚBLICA (sin sesión de User) para un ExternalPlayer
 * (comprador de cartones sin cuenta, captado por un vendedor — ver
 * App\Services\Roles\Player\External\ExternalPlayerLinkService).
 *
 * Deliberadamente NO usa BingoRoomPolicy ni $this->authorize(): esa policy
 * exige $user->hasRole('player') (ver BingoRoomPolicy::viewGame()), lo que
 * un ExternalPlayer sin cuenta jamás puede satisfacer. La autorización aquí
 * es el `link` mismo — un token de 28 caracteres aleatorios (ver
 * ExternalPlayerRepository::LINK_LENGTH) que actúa como credencial de
 * acceso; equivalente en seguridad a una URL firmada de un solo destinatario.
 *
 * NO exponer aquí ninguna acción que muta datos de otros jugadores ni de la
 * sala — sólo lectura de "mis cartones" + el gesto de reclamar bingo propio.
 */
final class ExternalPlayerGameController extends Controller
{
    public function __construct(
        private readonly BingoGameService $service,
        private readonly BingoWinnerDetectionService $winnerDetection,
        private readonly ExternalPlayerClaimVerifier $claimVerifier,
    ) {
    }

    /**
     * Verifica si el jugador externo tiene bingo en alguno de sus cartones.
     */
    public function checkBingo(string $link) : JsonResponse
    {
        $player = $this->resolvePlayer($link);

        // Ya tiene cuenta: el reclamo se hace desde ella, no por el enlace
        // público. Deja una sola vía de reclamo y evita que un enlace
        // filtrado (con un segundo factor débil) siga cantando por él.
        if ($player->converted_user_id !== null) {
            return response()->json([
                'success' => false,
                'code' => 'account_required',
                'message' => 'Ya tienes una cuenta: inicia sesión para cantar BINGO.',
            ], 403);
        }

        // Segundo factor: el link solo no basta para reclamar un premio.
        if (! $this->claimVerifier->isVerified($player)) {
            return response()->json([
                'success' => false,
                'code' => 'claim_verification_required',
                'message' => 'Confirma los últimos 4 dígitos de tu teléfono para cantar BINGO.',
            ], 403);
        }

        $room = BingoRoom::findOrFail($player->room_id);

        $winner = $this->winnerDetection->checkWinnerForExternalPlayer($room, (string) $player->id);

        if ($winner) {
            return response()->json([
                'success' => true,
                'hasBingo' => true,
                // Solo lo que la pantalla necesita: ids internos (jugador,
                // premio) no tienen por qué llegar a un cliente sin sesión.
                'winner' => array_intersect_key($winner, array_flip(['card_id', 'card_serial', 'prize', 'pattern', 'round'])),
                'message' => '¡BINGO! Has completado tu cartón.',
            ]);
        }

        return response()->json([
            'success' => true,
            'hasBingo' => false,
            'message' => 'No tienes bingo aún. Sigue atento.',
        ]);
    }

    /**
     * Estado actual del sorteo (API) — mismo contrato que
     * BingoGameController::drawState(), no depende de identidad del jugador.
     */
    public function drawState(string $link) : JsonResponse
    {
        $player = $this->resolvePlayer($link);
        $room = BingoRoom::findOrFail($player->room_id);

        return response()->json($this->service->getDrawState($room));
    }

    /**
     * Vista del juego de bingo para el jugador externo.
     */
    public function game(Request $request, string $link) : Response|SymfonyResponse
    {
        $player = $this->findActivePlayer($link);

        // Enlace vencido: en vez del error genérico, dice a quién pedir uno
        // nuevo (el comprador no tiene cuenta ni otra vía para saberlo).
        if ($player->expiration_date && $player->expiration_date->isPast()) {
            $status = $this->service->getExternalPlayerPurchaseStatus($player);

            return Inertia::render('Games/Bingo/ExternalLinkExpired', [
                'contact' => $status['commerce_name'] ?? $status['sold_by'],
                'soldBy' => $status['sold_by'],
            ])->toResponse($request)->setStatusCode(410);
        }
        $room = BingoRoom::findOrFail($player->room_id);

        $response = $this->service->getInGameDataForExternalPlayer($room, $player);
        $response['isLocal'] = app()->environment('local');
        $response['externalPlayer'] = [
            'link' => $player->link,
            'first_name' => $player->first_name,
            'last_name' => $player->last_name,
            // El teléfono completo NUNCA viaja al navegador: este enlace es
            // público y puede reenviarse. Solo se muestra enmascarado.
            'phone_masked' => $this->claimVerifier->mask($player->phone),
            'country_id' => (string) $player->country_id,
            // Ya tiene cuenta: el CTA pasa de "regístrate" a "inicia sesión".
            'converted' => $player->converted_user_id !== null,
            // Segundo factor para reclamar bingo (ver ExternalPlayerClaimVerifier).
            'claim_verification_required' => $player->converted_user_id === null
                && ! $this->claimVerifier->isVerified($player),
            // Pago en revisión / rechazado / premios y a quién acudir.
            'status' => $this->service->getExternalPlayerPurchaseStatus($player),
        ];

        return Inertia::render('Games/Bingo/Game/Index', $response);
    }

    /**
     * Cartones del jugador externo (API).
     */
    public function getUserCards(string $link) : JsonResponse
    {
        $player = $this->resolvePlayer($link);
        $room = BingoRoom::findOrFail($player->room_id);

        $room->loadMissing('status');
        $roomIsFinished = strtoupper($room->status?->code ?? '') === 'FINISHED';

        $cartons = $this->service->getUserCartonsForExternalPlayer((string) $player->id, $roomIsFinished);

        return response()->json([
            'success' => true,
            'data' => $cartons,
            'message' => 'Cartones obtenidos exitosamente',
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Reacción rápida (emoji) visible para toda la sala.
     */
    public function react(\Illuminate\Http\Request $request, string $link) : JsonResponse
    {
        $player = $this->resolvePlayer($link);
        $room = BingoRoom::findOrFail($player->room_id);
        $emoji = (string) $request->validate(['emoji' => ['required', 'string', 'max:8']])['emoji'];

        try {
            app(\App\Domains\Games\Bingo\Services\Game\BingoReactionService::class)
                ->react($room, 'ext:' . $player->id, $emoji);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 429);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Estado de compra y premios del jugador (API): pagos en revisión o
     * rechazados, premios y a quién acudir. La pantalla lo consulta cada
     * cierto tiempo para que un premio aprobado o un pago rechazado aparezca
     * sin recargar. Sin caché: es información del jugador.
     */
    public function status(string $link) : JsonResponse
    {
        $player = $this->resolvePlayer($link);

        return response()->json([
            'success' => true,
            'data' => $this->service->getExternalPlayerPurchaseStatus($player),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Confirma el segundo factor (últimos 4 dígitos del teléfono) que
     * habilita reclamar bingo desde este navegador.
     */
    public function verifyClaim(Request $request, string $link) : JsonResponse
    {
        $player = $this->resolvePlayer($link);
        $data = $request->validate(['phone_last4' => ['required', 'string', 'regex:/^\d{4}$/']]);

        $outcome = $this->claimVerifier->verify($player, $data['phone_last4'], (string) $request->ip());

        return match ($outcome['result']) {
            ExternalPlayerClaimVerifier::RESULT_OK => response()->json(['success' => true]),
            ExternalPlayerClaimVerifier::RESULT_LOCKED => response()->json([
                'success' => false,
                'message' => 'Demasiados intentos. Intenta de nuevo más tarde o pide ayuda a tu vendedor.',
                'retry_after' => $outcome['retry_after'],
            ], 429),
            default => response()->json([
                'success' => false,
                'message' => 'Los dígitos no coinciden con el teléfono registrado.',
            ], 422),
        };
    }

    /**
     * ExternalPlayer ACTIVE por link (aunque haya expirado), o 404.
     */
    private function findActivePlayer(string $link) : ExternalPlayer
    {
        $player = ExternalPlayer::where('link', $link)
            ->where('status', 'ACTIVE')
            ->first();

        if (! $player) {
            abort(404, 'Link no encontrado o inactivo.');
        }

        return $player;
    }

    /**
     * Resuelve el ExternalPlayer activo (no expirado) por su link, o 404.
     */
    private function resolvePlayer(string $link) : ExternalPlayer
    {
        $player = $this->findActivePlayer($link);

        if ($player->expiration_date && $player->expiration_date->isPast()) {
            abort(410, 'Este link de acceso ha expirado.');
        }

        return $player;
    }
}
