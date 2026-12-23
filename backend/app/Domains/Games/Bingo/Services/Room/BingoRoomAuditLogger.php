<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Room;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomAudit;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Request;

/**
 * Registra eventos de dominio sobre salas de bingo en la tabla bingo_room_audits.
 *
 * Uso:
 *   $this->auditLogger->log($room, 'status_changed', $actorRole, 'ACTIVE → CANCELLED', [...])
 */
final class BingoRoomAuditLogger
{
    public const EVENT_CANCELLED = 'cancelled';
    public const EVENT_CONFIG_CHANGED = 'config_changed';
    public const EVENT_CREATED_UNSCHEDULED = 'created_unscheduled';
    public const EVENT_DRAW_FINISHED = 'draw_finished';
    public const EVENT_DRAW_STARTED = 'draw_started';
    public const EVENT_MANUALLY_ACTIVATED = 'manually_activated';

    // --- Prize payout events ---
    public const EVENT_PRESENTER_ANNOUNCE = 'presenter_announce';
    public const EVENT_PRESENTER_BALL = 'presenter_ball';
    public const EVENT_PRESENTER_PAUSED = 'presenter_paused';
    public const EVENT_PRESENTER_RESUMED = 'presenter_resumed';
    public const EVENT_PRESENTER_UNDO = 'presenter_undo';
    public const EVENT_PRIZE_CANCELLED = 'prize_cancelled';
    public const EVENT_PRIZE_CREATED = 'prize_created';
    public const EVENT_PRIZE_PAYMENT_COMPLETED = 'prize_payment_completed';
    public const EVENT_PRIZE_PAYMENT_FAILED = 'prize_payment_failed';
    public const EVENT_PRIZE_PAYMENT_SUSPENDED = 'prize_payment_suspended';
    public const EVENT_REFUND_COMPLETED = 'refund_completed';
    public const EVENT_REFUND_FAILED = 'refund_failed';
    public const EVENT_REFUND_INITIATED = 'refund_initiated';
    public const EVENT_START_MODE_CHANGED = 'start_mode_changed';

    // --- Domain event constants ---
    public const EVENT_STATUS_CHANGED = 'status_changed';
    public const EVENT_WINNER_DECLARED = 'winner_declared';

    public function log(
        BingoRoom $room,
        string $event,
        string $actorRole,
        string $description = '',
        array $metadata = [],
        ?string $userId = null,
    ) : void {
        // En contexto CLI (Jobs, Commands) no hay request HTTP — evitar llamada a Request::ip().
        $isHttp = ! App::runningInConsole();

        BingoRoomAudit::create([
            'room_id' => (string) $room->id,
            'user_id' => $userId,
            'event' => $event,
            'actor_role' => $actorRole,
            'description' => $description,
            'metadata' => $metadata ?: null,
            'ip_address' => $isHttp ? Request::ip() : null,
            'user_agent' => $isHttp ? Request::userAgent() : null,
        ]);
    }
}
