<?php

namespace App\Domains\Games\Bingo\Services\Room;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * Auditoría de cambios de sala (qué cambió y quién: rol admin/creador) y consulta del rol admin de un usuario.
 * Extraído de BingoRoomCrudService.
 */
final class BingoRoomAuditRecorder
{
    /** Campos de la config que no se auditan (ids, fechas técnicas). */
    private const CONFIG_AUDIT_IGNORED = ['id', 'room_id', 'created_at', 'updated_at', 'deleted_at', 'unix_date'];

    /** Campos sensibles: se audita que cambiaron, nunca su valor. */
    private const CONFIG_AUDIT_MASKED = ['access_code', 'room_password'];

    /** Cache de rol admin por userId dentro de la request actual (evita doble query). */
    private array $adminRoleCache = [];

    public function __construct(private readonly BingoRoomAuditLogger $auditLogger)
    {
    }

    /**
     * Foto de la configuración editable de la sala (más el bote) para comparar antes/después.
     *
     * @return array<string, mixed>
     */
    public function configSnapshot(BingoRoom $room, ?BingoRoomConfig $config) : array
    {
        $data = $config ? Arr::except($config->getAttributes(), self::CONFIG_AUDIT_IGNORED) : [];
        $data['prize_pool'] = $room->prize_pool;

        return $data;
    }

    /**
     * Diferencias {campo: {from, to}}; compara numéricos por valor ("10.00" == "10").
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function diffSnapshots(array $before, array $after) : array
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $from = $before[$key] ?? null;
            $to = $after[$key] ?? null;
            $same = is_numeric($from) && is_numeric($to) ? (float) $from === (float) $to : $from == $to;
            if ($same) {
                continue;
            }
            $changes[$key] = in_array($key, self::CONFIG_AUDIT_MASKED, true)
                ? ['from' => '***', 'to' => '***']
                : ['from' => $from, 'to' => $to];
        }

        return $changes;
    }

    /**
     * Determina si el usuario tiene rol admin o superadmin vigente.
     */
    public function isUserAdmin(int $userId) : bool
    {
        return $this->resolveAdminRole($userId) !== null;
    }

    public function recordAudit(BingoRoom $room, string $event, ?string $description = null, array $metadata = []) : void
    {
        $userId = Auth::id();
        $actorRole = $userId ? $this->resolveActorRole((int) $userId, $room) : 'system';

        $this->auditLogger->log(
            $room,
            $event,
            $actorRole,
            $description ?? '',
            $metadata,
            $userId ? (string) $userId : null,
        );
    }

    /**
     * Resuelve el rol bajo el cual el usuario actúa sobre la sala,
     * para fines de auditoría: 'creator' | 'admin' | 'superadmin' | null
     */
    public function resolveActorRole(int $userId, BingoRoom $room) : ?string
    {
        if ((string) $room->creator_user_id === (string) $userId) {
            return 'creator';
        }

        return $this->resolveAdminRole($userId);
    }

    /**
     * Devuelve el prefijo del rol admin/superadmin activo del usuario, o null si no tiene.
     * Resultado cacheado en memoria para la duración de la request (evita doble query
     * cuando isUserAdmin() y resolveActorRole() se llaman en el mismo flujo).
     */
    public function resolveAdminRole(int $userId) : ?string
    {
        if (array_key_exists($userId, $this->adminRoleCache)) {
            return $this->adminRoleCache[$userId];
        }

        // orderBy con CASE en lugar de FIELD() para compatibilidad con SQLite en tests.
        $role = \DB::table('role_user')
            ->join('roles', 'role_user.role_id', '=', 'roles.id')
            ->where('role_user.user_id', $userId)
            ->whereIn('roles.prefix', ['admin', 'superadmin'])
            ->where(function($q) {
                $q->whereNull('role_user.expires_at')
                    ->orWhere('role_user.expires_at', '>', now());
            })
            ->orderByRaw("CASE roles.prefix WHEN 'superadmin' THEN 0 ELSE 1 END")
            ->value('roles.prefix');

        return $this->adminRoleCache[$userId] = $role;
    }
}
