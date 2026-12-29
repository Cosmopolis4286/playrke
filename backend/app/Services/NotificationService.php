<?php

namespace App\Services;

use App\Contracts\NotificationRepositoryInterface;
use App\Events\Notifications\NotificationCreated;
use App\Jobs\SendTelegramNotificationJob;
use App\Jobs\SendWebPushNotificationJob;
use App\Models\MovementType;
use App\Models\Notification;
use App\Models\PushSubscription;
use App\Models\TelegramLink;
use App\Services\Push\WebPushGateway;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Servicio optimizado para gestión de notificaciones de usuario
 *
 * Proporciona una capa de abstracción robusta para manejar notificaciones
 * persistentes con caching, validación y mejor rendimiento.
 */
final class NotificationService
{
    private const CACHE_TTL = 300; // 5 minutos
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 100;

    /** @var array<string, array<int, string>> */
    private array $mutedCache = [];

    public function __construct(
        private readonly NotificationRepositoryInterface $notificationRepository,
    ) {
    }

    /**
     * Limpiar notificaciones antiguas del sistema
     *
     * @param int $days Número de días para conservar
     *
     * @return int Número de notificaciones eliminadas
     */
    public function cleanupOldNotifications(int $days = 30) : int
    {
        return $this->notificationRepository->deleteOldNotifications($days);
    }

    /**
     * Eliminar todas las notificaciones del usuario autenticado
     *
     * @return int Número de notificaciones eliminadas
     */
    public function clearAll() : int
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return 0;
        }

        $result = $this->notificationRepository->deleteAllForUser($userId);
        $this->clearUserNotificationCache($userId);

        return $result;
    }

    public function create(
        string $userId,
        string $type,
        string $title,
        string $message,
        array $data = [],
    ) : Notification {
        $this->validateNotificationData($userId, $type, $title, $message);
        $data = $this->capData($data);

        // El jugador silenció este tipo (solo los de config('notifications.mutable_types')): no se guarda ni se envía.
        // Se devuelve una instancia sin persistir para no romper a quien usa el valor de retorno.
        if ($this->isMuted($userId, $type)) {
            return new Notification([
                'user_id' => $userId, 'type' => $type, 'title' => $title, 'message' => $message, 'data' => $data, 'is_read' => true,
            ]);
        }

        $notification = $this->notificationRepository->create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $data,
            'is_read' => false,
        ]);

        $this->clearUserNotificationCache($userId);

        // La notificación ya está guardada: un fallo al publicar en vivo (cola o Reverb caídos) no debe romper al
        // llamador ni, en un job reintentado, duplicar la fila.
        try {
            broadcast(new NotificationCreated($notification));
        } catch (Throwable $e) {
            Log::warning('[Notifications] No se pudo publicar la notificación en vivo', ['notification_id' => $notification->id, 'error' => $e->getMessage()]);
        }
        $this->forwardToTelegram($notification);
        $this->forwardToPush($notification);

        Log::info('Notification created', [
            'notification_id' => $notification->id,
            'user_id' => $userId,
            'type' => $type,
        ]);

        return $notification;
    }

    /**
     * Crear notificación de logro desbloqueado.
     */
    public function createAchievementUnlockedNotification(
        string $userId,
        string $achievementCode,
        string $achievementName,
        int $xpReward,
    ) : Notification {
        return $this->create(
            userId: $userId,
            type: 'ACHIEVEMENT_UNLOCKED',
            title: '🏆 ¡Logro Desbloqueado!',
            message: $xpReward > 0
                ? "Desbloqueaste \"{$achievementName}\" (+{$xpReward} XP)."
                : "Desbloqueaste \"{$achievementName}\".",
            data: [
                'achievement_code' => $achievementCode,
                'achievement_name' => $achievementName,
                'xp_reward' => $xpReward,
                'url' => '/profile#stats',
            ],
        );
    }

    /**
     * Aviso al VENDEDOR cuando el comercio (o un admin) revisa el comprobante
     * de una de sus ventas a un jugador externo. Antes el vendedor no se
     * enteraba: el comprador veía su link vacío hasta la aprobación, y si el
     * pago se rechazaba nadie le avisaba que debía devolverle el dinero.
     *
     * @param string $status APPROVED | REJECTED
     */
    public function createBingoSalePaymentReviewedNotification(
        string $sellerUserId,
        string $status,
        string $roomUuidCode,
        int $cardCount,
        float $amount,
        string $currencySymbol,
        ?string $buyerName = null,
        ?string $notes = null,
    ) : Notification {
        $approved = $status === 'APPROVED';
        $buyer = $buyerName ? " de {$buyerName}" : '';
        $amountLabel = $currencySymbol . number_format($amount, 2, ',', '.');

        $message = $approved
            ? "Se aprobó el pago{$buyer} ({$cardCount} cartón(es), {$amountLabel}) en la sala #{$roomUuidCode}. Ya puede ver y jugar sus cartones."
            : "Se rechazó el pago{$buyer} ({$cardCount} cartón(es), {$amountLabel}) en la sala #{$roomUuidCode}. Los cartones se anularon y el monto se te reembolsa: devuélveselo al comprador.";

        if ($notes) {
            $message .= " Nota: {$notes}";
        }

        return $this->create(
            userId: $sellerUserId,
            type: 'BINGO_SALE_PAYMENT_REVIEWED',
            title: $approved ? '✅ Pago aprobado' : '❌ Pago rechazado',
            message: $message,
            data: [
                'status' => $status,
                'room_uuid_code' => $roomUuidCode,
                'card_count' => $cardCount,
                'amount' => $amount,
                'currency_symbol' => $currencySymbol,
                'url' => '/bingo-card/generate',
            ],
        );
    }

    /** Aviso de que una sala de Bingo en la que el jugador tiene cartones empieza en pocos minutos. */
    public function createBingoStartingSoonNotification(string $userId, string $roomUuidCode, int $minutes, ?string $roomId = null) : Notification
    {
        return $this->create(
            userId: $userId,
            type: 'BINGO_STARTING_SOON',
            title: '⏰ Tu bingo empieza pronto',
            message: "La sala #{$roomUuidCode} empieza en {$minutes} " . ($minutes === 1 ? 'minuto' : 'minutos') . '. ¡Entra con tus cartones!',
            data: ['room_id' => $roomId, 'room_uuid_code' => $roomUuidCode, 'minutes' => $minutes, 'url' => '/bingo/my-games'],
        );
    }

    /**
     * Crear notificaciones masivas para múltiples usuarios
     */
    public function createBulk(
        array $userIds,
        string $type,
        string $title,
        string $message,
        array $data = [],
    ) : Collection {
        $this->validateNotificationData('', $type, $title, $message);

        $notifications = collect();

        foreach (array_values(array_unique(array_map('strval', $userIds))) as $userId) {
            try {
                $notification = $this->create($userId, $type, $title, $message, $data);
                $notifications->push($notification);
            } catch (Exception $e) {
                Log::error('Failed to create bulk notification', [
                    'user_id' => $userId,
                    'type' => $type,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $notifications;
    }

    /**
     * Notificación al jugador tras comprar cartones de bingo exitosamente.
     * Antes de esto, una compra solo dejaba rastro en la respuesta HTTP
     * síncrona y en WebSocket best-effort (ver
     * BingoCardGenerateService::playerBuyFromGameRooms()) — si el jugador
     * cerraba la pestaña o Reverb estaba caído, no quedaba ningún registro
     * accesible después de "compré N cartones en tal sala a tal hora".
     */
    public function createCardPurchaseNotification(
        string $userId,
        string $roomUuidCode,
        int $cardCount,
        float $amount,
        string $currencySymbol,
        ?string $roomId = null,
    ) : Notification {
        return $this->create(
            userId: $userId,
            type: 'BINGO_CARD_PURCHASE',
            title: '🎟️ Compra confirmada',
            message: "Compraste {$cardCount} cartón(es) en la sala #{$roomUuidCode} por {$currencySymbol}{$amount}.",
            data: [
                'room_id' => $roomId,
                'room_uuid_code' => $roomUuidCode,
                'card_count' => $cardCount,
                'amount' => $amount,
                'currency_symbol' => $currencySymbol,
                'url' => $roomId ? '/bingo/my-games' : null,
            ],
        );
    }

    /**
     * Notificación al usuario cuando su depósito es aprobado o rechazado.
     */
    public function createDepositResultNotification(
        string $userId,
        string $status,       // COMPLETED | REJECTED
        float $amount,
        string $currencySymbol,
        ?string $playerMessage = null,
        ?string $movementId = null,
    ) : Notification {
        $approved = $status === 'COMPLETED';

        $title = $approved ? '✅ Depósito Aprobado' : '❌ Depósito Rechazado';
        $message = $approved
            ? "Tu depósito de {$currencySymbol}{$amount} ha sido acreditado a tu billetera."
            : "Tu depósito de {$currencySymbol}{$amount} fue rechazado." . ($playerMessage ? " Motivo: {$playerMessage}" : '');

        return $this->create(
            userId: $userId,
            type: 'WALLET_UPDATED',
            title: $title,
            message: $message,
            data: [
                'movement_type' => 'DEPOSIT',
                'movement_status' => $status,
                'amount' => $amount,
                'currency_symbol' => $currencySymbol,
                'player_message' => $playerMessage,
                'movement_id' => $movementId,
                'url' => $movementId ? "/wallet#movement/{$movementId}" : '/wallet',
            ],
        );
    }

    /**
     * Crear notificación de subida de nivel.
     */
    public function createLevelUpNotification(string $userId, int $newLevel, int $totalXp) : Notification
    {
        return $this->create(
            userId: $userId,
            type: 'LEVEL_UP',
            title: '⬆️ ¡Subiste de Nivel!',
            message: "Alcanzaste el nivel {$newLevel}.",
            data: [
                'new_level' => $newLevel,
                'total_xp' => $totalXp,
                'url' => '/profile#stats',
            ],
        );
    }

    /**
     * Crear notificación de misión diaria completada.
     */
    public function createMissionCompletedNotification(
        string $userId,
        string $missionCode,
        string $missionName,
        int $xpReward,
    ) : Notification {
        return $this->create(
            userId: $userId,
            type: 'MISSION_COMPLETED',
            title: '🎯 ¡Misión Completada!',
            message: $xpReward > 0
                ? "Completaste \"{$missionName}\" (+{$xpReward} XP)."
                : "Completaste \"{$missionName}\".",
            data: [
                'mission_code' => $missionCode,
                'mission_name' => $missionName,
                'xp_reward' => $xpReward,
                'url' => '/profile#missions',
            ],
        );
    }

    /**
     * Notificación genérica al usuario cuando un movimiento de tipo custom
     * (catálogo MovementType, fuera de DEPOSIT/WITHDRAWAL) es aprobado o
     * rechazado.
     */
    public function createMovementResultNotification(
        string $userId,
        string $movementType,
        string $status,       // COMPLETED | REJECTED
        float $amount,
        string $currencySymbol,
        string $typeLabel,
        ?string $playerMessage = null,
        ?string $movementId = null,
    ) : Notification {
        $approved = $status === 'COMPLETED';

        $title = $approved ? "✅ {$typeLabel} aprobado" : "❌ {$typeLabel} rechazado";
        $message = $approved
            ? "Tu movimiento de {$currencySymbol}{$amount} ({$typeLabel}) fue procesado exitosamente."
            : "Tu movimiento de {$currencySymbol}{$amount} ({$typeLabel}) fue rechazado." . ($playerMessage ? " Motivo: {$playerMessage}" : '');

        return $this->create(
            userId: $userId,
            type: 'WALLET_UPDATED',
            title: $title,
            message: $message,
            data: [
                'movement_type' => $movementType,
                'movement_status' => $status,
                'amount' => $amount,
                'currency_symbol' => $currencySymbol,
                'player_message' => $playerMessage,
                'movement_id' => $movementId,
                'url' => $movementId ? "/wallet#movement/{$movementId}" : '/wallet',
            ],
        );
    }

    /**
     * Notificación in-app a un superadmin cuando un permiso individual de
     * otro usuario expiró automáticamente (job) o está por expirar.
     */
    public function createSpecificPermissionExpiryNotification(
        string $superadminId,
        string $affectedUserId,
        string $affectedUserName,
        string $permissionName,
        bool $alreadyExpired,
        ?string $expiresAt = null,
    ) : Notification {
        $title = $alreadyExpired
            ? '🔒 Permiso individual expirado'
            : '⏳ Permiso individual por expirar';

        $message = $alreadyExpired
            ? "El permiso '{$permissionName}' de {$affectedUserName} expiró y fue revocado automáticamente."
            : "El permiso '{$permissionName}' de {$affectedUserName} expira pronto" . ($expiresAt ? " ({$expiresAt})" : '') . '.';

        return $this->create(
            userId: $superadminId,
            type: 'SYSTEM',
            title: $title,
            message: $message,
            data: [
                'affected_user_id' => $affectedUserId,
                'affected_user_name' => $affectedUserName,
                'permission_name' => $permissionName,
                'expires_at' => $expiresAt,
                'already_expired' => $alreadyExpired,
                'url' => "/admin/users?open_permissions={$affectedUserId}",
            ],
        );
    }

    /** Aviso al anfitrión de que un invitado rechazó. Solo lleva el nombre de usuario del invitado. */
    public function createStopInvitationDeclinedNotification(string $hostId, string $inviteeName, string $roomTitle) : Notification
    {
        return $this->create(
            userId: $hostId,
            type: 'STOP_INVITATION_DECLINED',
            title: '🎮 Invitación rechazada',
            message: "{$inviteeName} rechazó tu invitación a «{$roomTitle}».",
            data: ['invitee' => $inviteeName, 'room_title' => $roomTitle, 'url' => '/stop'],
        );
    }

    /** Invitación directa a una sala de Stop. No lleva el código de la sala: se acepta desde la pantalla de Stop. */
    public function createStopInvitationNotification(string $userId, string $hostName, string $roomTitle) : Notification
    {
        return $this->create(
            userId: $userId,
            type: 'STOP_INVITATION',
            title: '🎮 Te invitaron a una sala de Stop',
            message: "{$hostName} te invitó a «{$roomTitle}». Acepta desde la pantalla de Stop.",
            data: ['host' => $hostName, 'room_title' => $roomTitle, 'url' => '/stop'],
        );
    }

    /** La mesa de Trivia PvP se completó y la partida empieza: avisa a quien ya no tiene la pantalla de búsqueda abierta. */
    public function createTriviaPvpMatchedNotification(string $userId, string $gameId, int $players) : Notification
    {
        return $this->create(
            userId: $userId,
            type: 'TRIVIA_PVP_MATCHED',
            title: '⚔️ Tu partida PvP está lista',
            message: "Se completó tu mesa de {$players} jugadores: la partida de Trivia empieza ya. Entra para jugar.",
            data: ['game_id' => $gameId, 'players' => $players, 'url' => '/trivia/play/' . $gameId],
        );
    }

    /** Aviso a un admin de que una pregunta del banco acumula reportes de jugadores sin revisar. */
    public function createTriviaQuestionReportedNotification(string $adminId, string $questionText, int $reports) : Notification
    {
        return $this->create(
            userId: $adminId,
            type: 'TRIVIA_QUESTION_REPORTED',
            title: '⚑ Pregunta de Trivia reportada',
            message: '«' . mb_strimwidth($questionText, 0, 80, '…') . "» tiene {$reports} reportes de jugadores sin revisar.",
            data: ['reports' => $reports, 'url' => '/trivia-questions/reports'],
        );
    }

    /**
     * Crear notificación de inscripción a trivia
     */
    public function createTriviaRegistrationNotification(
        string $userId,
        string $roomTitle,
        string $roomCode,
        ?float $entryFee = null,
        ?string $currencySymbol = null,
    ) : Notification {
        $title = '🎮 ¡Inscripción Exitosa!';

        if ($entryFee && $entryFee > 0) {
            $message = "Te has inscrito a la trivia '{$roomTitle}' ({$roomCode}). Se descontó {$currencySymbol}{$entryFee} de tu billetera.";
        } else {
            $message = "Te has inscrito gratuitamente a la trivia '{$roomTitle}' ({$roomCode}).";
        }

        return $this->create(
            userId: $userId,
            type: 'TRIVIA_REGISTRATION',
            title: $title,
            message: $message,
            data: [
                'room_title' => $roomTitle,
                'room_code' => $roomCode,
                'entry_fee' => $entryFee,
                'currency_symbol' => $currencySymbol,
                'url' => "/trivia/room/{$roomCode}/lobby",
            ],
        );
    }

    /** Aviso de que una sala de Trivia programada empieza en pocos minutos. */
    public function createTriviaStartingSoonNotification(string $userId, string $roomTitle, string $roomCode, int $minutes) : Notification
    {
        return $this->create(
            userId: $userId,
            type: 'TRIVIA_STARTING_SOON',
            title: '⏰ Tu trivia empieza pronto',
            message: "'{$roomTitle}' empieza en {$minutes} " . ($minutes === 1 ? 'minuto' : 'minutos') . '. ¡Entra a la sala!',
            data: ['room_title' => $roomTitle, 'room_code' => $roomCode, 'minutes' => $minutes, 'url' => "/trivia/room/{$roomCode}/lobby"],
        );
    }

    /**
     * Crear notificación de actualización de billetera
     */
    public function createWalletNotification(
        string $userId,
        float $balance,
        string $currencySymbol,
        string $movementType,
        float $amount,
        ?string $movementId = null,
        ?string $reason = null,
    ) : Notification {
        $catalogType = MovementType::catalog()->get($movementType);
        $label = $catalogType->label ?? match ($movementType) {
            'CARD_PURCHASE' => 'Compra de cartón',
            default => 'Movimiento de billetera',
        };
        $isCredit = $catalogType->is_credit ?? ! in_array($movementType, ['WITHDRAWAL', 'PURCHASE', 'CARD_PURCHASE', 'TRIVIA_ENTRY'], true);

        $title = match ($movementType) {
            'DEPOSIT' => '💰 Depósito Recibido',
            'WITHDRAWAL' => '💸 Retiro Realizado',
            'PURCHASE', 'CARD_PURCHASE' => '🎫 Compra de Cartones',
            'PRIZE' => '🏆 ¡Premio Ganado!',
            'REFUND' => '↩️ Reembolso Recibido',
            'TRIVIA_ENTRY' => '🧠 Entrada a Trivia',
            'RKE_COMMISSION' => '💼 Comisión Recibida',
            default => "💳 {$label}",
        };

        $verb = $isCredit ? 'recibido' : 'gastado';
        $message = match ($movementType) {
            'DEPOSIT' => "Has recibido {$currencySymbol}{$amount}",
            'WITHDRAWAL' => "Has retirado {$currencySymbol}{$amount}",
            'PURCHASE', 'CARD_PURCHASE' => "Has gastado {$currencySymbol}{$amount} en cartones",
            'PRIZE' => "Ganaste {$currencySymbol}{$amount}",
            'REFUND' => "Se reembolsaron {$currencySymbol}{$amount} a tu billetera",
            'TRIVIA_ENTRY' => "Has gastado {$currencySymbol}{$amount} en una entrada de trivia",
            'RKE_COMMISSION' => "Has recibido {$currencySymbol}{$amount} por comisión",
            default => "Has {$verb} {$currencySymbol}{$amount} — {$label}",
        };

        // Motivo opcional ingresado por el admin (ej. carga de saldo) — se
        // anexa al mensaje solo cuando aporta contexto real, no cuando es el
        // texto por defecto genérico del backend.
        if ($reason && $reason !== 'Carga de saldo por administrador') {
            $message .= " — {$reason}";
        }

        return $this->create(
            userId: $userId,
            type: 'WALLET_UPDATED',
            title: $title,
            message: $message,
            data: [
                'balance' => $balance,
                'currency_symbol' => $currencySymbol,
                'movement_type' => $movementType,
                'movement_type_label' => $label,
                'is_credit' => $isCredit,
                'amount' => $amount,
                'movement_id' => $movementId,
                'reason' => $reason,
                'url' => $movementId ? "/wallet#movement/{$movementId}" : '/wallet',
            ],
        );
    }

    /**
     * Notificación in-app al propio usuario cuando su PIN de retiro fue
     * fijado o cambiado — mismo criterio de seguridad que un email de
     * "tu contraseña fue cambiada": si el cambio no lo hizo el dueño real
     * de la cuenta (sesión comprometida que ya conocía current_password),
     * esta es la señal que le permite reaccionar.
     */
    public function createWithdrawalPinChangedNotification(string $userId) : Notification
    {
        return $this->create(
            userId: $userId,
            type: 'SYSTEM',
            title: '🔒 PIN de retiro actualizado',
            message: 'Tu PIN de retiro fue configurado o cambiado. Si no fuiste tú, contacta soporte de inmediato.',
            data: ['url' => '/profile#security'],
        );
    }

    /**
     * Notificación al usuario cuando su retiro es aprobado o rechazado.
     */
    public function createWithdrawalResultNotification(
        string $userId,
        string $status,       // COMPLETED | REJECTED
        float $amount,
        string $currencySymbol,
        ?string $playerMessage = null,
        ?string $movementId = null,
    ) : Notification {
        $approved = $status === 'COMPLETED';

        $title = $approved ? '✅ Retiro Aprobado' : '↩️ Retiro Rechazado — Saldo Reintegrado';
        $message = $approved
            ? "Tu retiro de {$currencySymbol}{$amount} fue procesado exitosamente."
            : "Tu retiro de {$currencySymbol}{$amount} fue rechazado y el saldo fue devuelto a tu billetera." . ($playerMessage ? " Motivo: {$playerMessage}" : '');

        return $this->create(
            userId: $userId,
            type: 'WALLET_UPDATED',
            title: $title,
            message: $message,
            data: [
                'movement_type' => 'WITHDRAWAL',
                'movement_status' => $status,
                'amount' => $amount,
                'currency_symbol' => $currencySymbol,
                'player_message' => $playerMessage,
                'movement_id' => $movementId,
                'url' => $movementId ? "/wallet#movement/{$movementId}" : '/wallet',
            ],
        );
    }

    /**
     * Eliminar una notificación
     */
    public function delete(string $notificationId) : bool
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return false;
        }

        $notification = $this->notificationRepository->findById($notificationId);

        if (! $notification || $notification->user_id !== $userId) {
            Log::warning('Unauthorized notification deletion attempt', [
                'notification_id' => $notificationId,
                'user_id' => $userId,
            ]);

            return false;
        }

        $result = $this->notificationRepository->delete($notificationId);

        if ($result) {
            $this->clearUserNotificationCache($userId);
        }

        return $result;
    }

    /**
     * Formatear notificaciones para respuesta JSON
     */
    public function formatNotifications(Collection $notifications) : array
    {
        return $notifications->map(function(Notification $notification) {
            return [
                'id' => $notification->id,
                'type' => $notification->type,
                'title' => $notification->title,
                'message' => $notification->message,
                'data' => $notification->data,
                'is_read' => $notification->is_read,
                'read_at' => $notification->read_at?->toISOString(),
                'created_at' => $notification->created_at->toISOString(),
                'formatted_time' => $notification->created_at->diffForHumans(),
                'type_color' => $notification->getTypeColor(),
                'type_icon' => $notification->getTypeIcon(),
            ];
        })->toArray();
    }

    /**
     * Contar notificaciones no leídas del usuario autenticado
     */
    public function getUnreadCount() : int
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return 0;
        }

        $cacheKey = "unread_count_{$userId}";

        return Cache::remember($cacheKey, self::CACHE_TTL, function() use ($userId) {
            return $this->notificationRepository->countUnreadByUser($userId);
        });
    }

    /**
     * Obtener notificaciones no leídas del usuario autenticado.
     *
     * Sin caché: la clave era fija por usuario (ignoraba límite y filtros) y la consulta ya cuesta ~0,5 ms con el índice
     * (user_id, is_read, created_at). El contador sí se cachea (se pide en cada página).
     */
    public function getUnreadNotifications(int $limit = self::DEFAULT_LIMIT) : Collection
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return collect([]);
        }

        return $this->notificationRepository->getUnreadByUser($userId, min(max($limit, 1), self::MAX_LIMIT));
    }

    /**
     * Obtener notificaciones del usuario autenticado (sin caché, ver getUnreadNotifications). Con el navbar, que pide las
     * 25 últimas en cada página, el resultado se memoriza dentro de la petición.
     */
    public function getUserNotifications(array $filters = [], int $limit = self::DEFAULT_LIMIT) : Collection
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return collect([]);
        }

        return $this->notificationRepository->getByUser($userId, $filters, min(max($limit, 1), self::MAX_LIMIT));
    }

    /**
     * Marcar todas las notificaciones del usuario como leídas
     *
     * @return int Número de notificaciones actualizadas
     */
    public function markAllAsRead() : int
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return 0;
        }

        $result = $this->notificationRepository->markAllAsReadForUser($userId);

        if ($result > 0) {
            $this->clearUserNotificationCache($userId);
        }

        return $result;
    }

    /**
     * Marcar una notificación como leída
     */
    public function markAsRead(string $notificationId) : bool
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return false;
        }

        $notification = $this->notificationRepository->findById($notificationId);

        if (! $notification || $notification->user_id !== $userId) {
            Log::warning('Unauthorized notification access attempt', [
                'notification_id' => $notificationId,
                'user_id' => $userId,
            ]);

            return false;
        }

        $result = $this->notificationRepository->markAsRead($notificationId);

        if ($result) {
            $this->clearUserNotificationCache($userId);
        }

        return $result;
    }

    /** Tipos silenciados por el jugador (memorizados por petición; los de config no silenciables se ignoran). */
    public function mutedTypes(string $userId) : array
    {
        return $this->mutedCache[$userId] ??= DB::table('notification_muted_types')->where('user_id', $userId)->pluck('type')->all();
    }

    /**
     * Página de notificaciones (centro de notificaciones): {data, has_more}. Pide uno extra para saber si hay más sin
     * un COUNT.
     *
     * @return array{data: array, has_more: bool}
     */
    public function pageForUser(array $filters, int $page, int $perPage) : array
    {
        $userId = $this->getCurrentUserId();
        if (! $userId) {
            return ['data' => [], 'has_more' => false];
        }

        $perPage = min(max($perPage, 1), self::MAX_LIMIT);
        $rows = $this->notificationRepository->pageByUser($userId, $filters, max($page, 1), $perPage + 1);

        return [
            'data' => $this->formatNotifications($rows->take($perPage)),
            'has_more' => $rows->count() > $perPage,
        ];
    }

    /** Reemplaza los tipos silenciados; solo se aceptan los de config('notifications.mutable_types'). */
    public function setMutedTypes(string $userId, array $types) : array
    {
        $allowed = (array) config('notifications.mutable_types', []);
        $types = array_values(array_unique(array_intersect($types, $allowed)));

        DB::transaction(function() use ($userId, $types) {
            DB::table('notification_muted_types')->where('user_id', $userId)->whereNotIn('type', $types ?: [''])->delete();
            $existing = DB::table('notification_muted_types')->where('user_id', $userId)->pluck('type')->all();
            $new = array_diff($types, $existing);
            if ($new !== []) {
                DB::table('notification_muted_types')->insert(array_map(fn ($t) => ['user_id' => $userId, 'type' => $t, 'created_at' => now()], array_values($new)));
            }
        });
        unset($this->mutedCache[$userId]);

        return $types;
    }

    /**
     * Crear una nueva notificación para un usuario
     *
     * @param string $userId  ID del usuario destinatario
     * @param string $type    Tipo de notificación
     * @param string $title   Título de la notificación
     * @param string $message Mensaje de la notificación
     * @param array  $data    Datos adicionales
     *
     * @throws InvalidArgumentException
     */
    /**
     * Limita los textos de `data` (y los anidados) y quita caracteres invisibles o de control.
     *
     * @param array<int|string, mixed> $data
     *
     * @return array<int|string, mixed>
     */
    private function capData(array $data, int $depth = 0) : array
    {
        $max = (int) config('text.notification_data_string_max', 500);

        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = mb_substr(\App\Support\SafeText::clean($value), 0, $max);
            } elseif (is_array($value) && $depth < 5) {
                $data[$key] = $this->capData($value, $depth + 1);
            }
        }

        return $data;
    }

    /**
     * Limpiar cache de notificaciones de usuario
     */
    private function clearUserNotificationCache(string $userId) : void
    {
        Cache::forget("unread_count_{$userId}");
    }

    /** Reenvía por Web Push (en cola) los tipos permitidos a quien tenga algún navegador suscrito. */
    private function forwardToPush(Notification $notification) : void
    {
        try {
            if (! in_array($notification->type, (array) config('webpush.notify_types', []), true) || ! app(WebPushGateway::class)->configured()) {
                return;
            }

            if (PushSubscription::where('user_id', $notification->user_id)->exists()) {
                SendWebPushNotificationJob::dispatch((string) $notification->id)->afterCommit();
            }
        } catch (Throwable $e) {
            // El push nunca debe impedir que la notificación interna se cree.
            Log::warning('[Push] No se pudo encolar el aviso', ['error' => $e->getMessage()]);
        }
    }

    /** Reenvía por Telegram (en cola) los tipos permitidos a quien tenga el bot vinculado y activo. */
    private function forwardToTelegram(Notification $notification) : void
    {
        try {
            if (! in_array($notification->type, (array) config('telegram.notify_types', []), true)) {
                return;
            }

            $linked = TelegramLink::where('user_id', $notification->user_id)->where('enabled', true)->whereNull('blocked_at')->exists();
            if ($linked) {
                SendTelegramNotificationJob::dispatch((string) $notification->id)->afterCommit();
            }
        } catch (Throwable $e) {
            // Telegram nunca debe impedir que la notificación interna se cree.
            Log::warning('[Telegram] No se pudo encolar el aviso', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Obtener el ID del usuario autenticado
     */
    private function getCurrentUserId() : ?string
    {
        $userId = Auth::id();

        return $userId ? (string) $userId : null;
    }

    private function isMuted(string $userId, string $type) : bool
    {
        if ($userId === '' || ! in_array($type, (array) config('notifications.mutable_types', []), true)) {
            return false;
        }

        try {
            return in_array($type, $this->mutedTypes($userId), true);
        } catch (Throwable $e) {
            // Sin poder leer las preferencias se entrega (nunca se pierde un aviso por esto).
            return false;
        }
    }

    /**
     * Validar datos de notificación
     *
     * @throws InvalidArgumentException
     */
    private function validateNotificationData(
        string $userId,
        string $type,
        string $title,
        string $message,
    ) : void {
        if (! empty($userId) && ! is_string($userId)) {
            throw new InvalidArgumentException('User ID must be a string');
        }

        if (empty($type) || ! is_string($type)) {
            throw new InvalidArgumentException('Type is required and must be a string');
        }

        if (empty($title) || ! is_string($title)) {
            throw new InvalidArgumentException('Title is required and must be a string');
        }

        if (empty($message) || ! is_string($message)) {
            throw new InvalidArgumentException('Message is required and must be a string');
        }

        if (! array_key_exists($type, Notification::TYPES)) {
            Log::warning('Unknown notification type', ['type' => $type]);
        }
    }
}
