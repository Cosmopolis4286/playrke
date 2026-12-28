<?php

namespace App\Models;

use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Models\Concerns\HasHashedRouteKey;
use App\Models\Roles\Commerce;
use App\Models\Roles\Company;
use App\Models\Roles\Customer;
use App\Models\Roles\Seller;
use App\Models\Roles\Subsidiary;
use App\Models\Roles\Treasurer;
use App\Traits\Auditable;
use App\Traits\SnowflakeId;
use BackedEnum;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

/**
 * Modelo User con Snowflake IDs
 *
 * Este modelo representa los usuarios del sistema, incluyendo roles,
 * referencias, entidades relacionadas y helpers de acceso.
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use Auditable;
    use HasFactory;
    use HasHashedRouteKey;
    use HasRoles {
        HasRoles::hasPermissionTo as protected spatieHasPermissionTo;
    }
    use Notifiable;
    use SnowflakeId;
    use SoftDeletes;

    /**
     * Estados disponibles para usuarios
     */
    public const STATUSES = [
        'ACTIVE' => 'Activo',
        'INACTIVE' => 'Inactivo',
        'DELETED' => 'Eliminado',
        'SUSPENDED' => 'Suspendido',
        'PENDING_VERIFICATION' => 'Pendiente de verificación',
    ];

    /**
     * Indica si el ID es auto-incremental
     */
    public $incrementing = false;

    /**
     * Campos adicionales que se incluyen en las respuestas JSON
     */
    protected $appends = [
        'full_name',
    ];

    /**
     * Eventos que disparan una alerta (Log::critical(), visible en /logs) al
     * ocurrir — borrar una cuenta de usuario es el único caso universalmente
     * sensible; otros eventos (ej. cambio de rol) requieren definir la regla
     * de negocio exacta antes de alertar, no se asume aquí.
     */
    protected array $auditAlertEvents = [
        'deleted',
        'force_deleted',
    ];

    /**
     * Campos excluidos del registro de auditoría (App\Traits\Auditable) —
     * no deben quedar en texto plano en audits.old_values/new_values.
     */
    protected array $auditHidden = [
        'password',
        'demo_password',
        'withdrawal_pin_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Campos que deben ser convertidos a tipos específicos
     */
    protected $casts = [
        'country_id' => 'string',
        'time_zone_id' => 'string',
        'birth_date' => 'date',
        'is_demo_user' => 'boolean',
        'is_system_account' => 'boolean',
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'first_purchase_at' => 'datetime',
        'login_streak_days' => 'integer',
        'best_login_streak_days' => 'integer',
        'is_email_notifications_enabled' => 'boolean',
        'is_two_factor_enabled' => 'boolean',
        'two_factor_secret' => 'encrypted',
        'two_factor_recovery_codes' => 'encrypted:array',
        'two_factor_confirmed_at' => 'datetime',
        'user_preferences' => 'array',
        'specific_permissions' => 'array',
        'tos_accepted_at' => 'datetime',
        'kyc_level' => 'integer',
        'kyc_verified_at' => 'datetime',
        'withdrawal_pin_set_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Campos que pueden ser asignados masivamente
     */
    protected $fillable = [
        'username',
        'first_name',
        'last_name',
        'password',
        'profile_photo_url',
        'email',
        'phone_number',
        'birth_date',
        'country_id',
        'time_zone_id',
        'referral_code',
        'referred_by_user_id',
        'email_verified_at',
        'status',
        'is_demo_user',
        'demo_password',
        'last_login_at',
        'first_purchase_at',
        'last_login_ip',
        'login_streak_days',
        'best_login_streak_days',
        'is_email_notifications_enabled',
        'is_two_factor_enabled',
        'user_preferences',
        // specific_permissions: deprecated, reemplazada por specificPermissionGrants()
        // (tabla user_specific_permission_grants, soporta expiración). Se mantiene en
        // fillable/casts temporalmente por compatibilidad de lectura de datos
        // históricos; ver comando de backfill en Console/Commands.
        'specific_permissions',
        'bio',
        'tos_accepted_version',
        'tos_accepted_at',
        'tos_accepted_ip',
        'kyc_level',
        'kyc_status',
        'kyc_verified_at',
        'kyc_rejection_reason',
        'is_system_account',
    ];

    /**
     * Campos ocultos en serialización JSON
     */
    protected $hidden = [
        'password',
        'withdrawal_pin_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Tipo de la clave primaria
     */
    protected $keyType = 'string';

    /**
     * Clave primaria del modelo
     */
    protected $primaryKey = 'id';

    /**
     * Nombre de la tabla en la base de datos
     */
    protected $table = 'users';

    /**
     * Memoización por instancia de activeSpecificPermissionNames() — ver ese
     * método. null = aún no calculado, [] = calculado y sin permisos activos.
     *
     * @var array<int, string>|null
     */
    private ?array $specificPermissionNamesCache = null;

    /**
     * Logros del usuario
     *
     * @return BelongsToMany<Achievement>
     */
    public function achievements() : BelongsToMany
    {
        return $this->belongsToMany(Achievement::class, 'user_achievements')
            ->withPivot(['unlocked_at', 'progress_data', 'is_seen'])
            ->withTimestamps();
    }

    /**
     * Limpiar todos los permisos específicos del usuario
     */
    public function clearSpecificPermissions() : void
    {
        $this->specificPermissionGrants()
            ->active()
            ->update(['revoked_at' => now(), 'revoked_reason' => UserSpecificPermissionGrant::REVOKED_REASON_MANUAL]);

        $this->specificPermissionNamesCache = null;
    }

    /**
     * Comercio asociado (si rol commerce)
     *
     * @return HasOne<Commerce>
     */
    public function commerce() : HasOne
    {
        return $this->hasOne(Commerce::class, 'user_id');
    }

    /**
     * Compañías asociadas (si aplica)
     *
     * @return BelongsToMany<Company>
     */
    public function companies() : BelongsToMany
    {
        return $this->belongsToMany(Company::class)
            ->withPivot('role_id')
            ->withTimestamps();
    }

    /**
     * País al que pertenece el usuario
     *
     * @return BelongsTo<Country, self>
     */
    public function country() : BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_id');
    }

    /**
     * Customer asociado (si rol customer)
     *
     * @return HasOne<Customer>
     */
    public function customer() : HasOne
    {
        return $this->hasOne(Customer::class, 'user_id');
    }

    /**
     * Devuelve un array de entidades asociadas según los roles del usuario
     */
    public function entities() : array
    {
        $entities = [];

        foreach ($this->roles as $role) {
            $entities[$role->prefix] = match (strtolower((string) $role->prefix)) {
                'commerce' => $this->commerce,
                'seller' => $this->seller,
                default => null,
            };
        }

        return $entities;
    }

    /**
     * Historial de participaciones en partidas (bingo/trivia), fuente de
     * "partidas jugadas" y "partidas ganadas" para logros y estadísticas.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<GameParticipation>
     */
    public function gameParticipations() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GameParticipation::class);
    }

    /**
     * Obtiene el número total de logros desbloqueados
     */
    public function getAchievementsCount() : int
    {
        return $this->achievements()->count();
    }

    /**
     * Obtener todos los permisos del usuario como array de nombres: heredados
     * por rol (Spatie, vía roles()/role_has_permissions) + específicos del
     * usuario (grants activos y no expirados). Fuente única para menús/gates
     * que necesiten la lista completa en vez de verificar un permiso puntual.
     *
     * @return array<int, string>
     */
    public function getAllPermissionNames() : array
    {
        $viaRoles = $this->getAllPermissions()->pluck('name')->all();

        return array_values(array_unique(array_merge($viaRoles, $this->activeSpecificPermissionNames())));
    }

    /**
     * Obtiene el nivel actual del usuario
     */
    public function getCurrentLevel() : int
    {
        return $this->userLevel?->current_level ?? 1;
    }

    /**
     * Obtiene el XP actual del usuario
     */
    public function getCurrentXp() : int
    {
        return $this->userLevel?->current_xp ?? 0;
    }

    /**
     * Nombre completo del usuario
     */
    public function getFullNameAttribute() : string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /** Total de partidas jugadas (todas las fuentes de juego), desde game_participations. */
    public function getGamesPlayedCountAttribute() : int
    {
        return $this->gameParticipations()->count();
    }

    /** Total de partidas ganadas, desde game_participations. */
    public function getGamesWonCountAttribute() : int
    {
        return $this->gameParticipations()->where('won', true)->count();
    }

    /**
     * Obtiene el progreso del nivel en porcentaje
     */
    public function getLevelProgress() : float
    {
        return $this->userLevel?->progress_percentage ?? 0.0;
    }

    /**
     * Obtiene o crea el nivel del usuario
     */
    public function getOrCreateLevel() : UserLevel
    {
        if ($this->userLevel) {
            return $this->userLevel;
        }

        // firstOrCreate + setRelation: antes la fila recién creada no quedaba en la relación, así que el
        // siguiente grant de XP sobre la MISMA instancia creaba otra fila (user_levels no tenía índice
        // único) y ese XP se perdía o quedaba repartido entre filas duplicadas.
        $level = UserLevel::firstOrCreate(['user_id' => $this->id], [
            'current_level' => 1,
            'current_xp' => 0,
            'total_xp' => 0,
            'xp_to_next_level' => 1000,
        ]);
        $this->setRelation('userLevel', $level);

        return $level;
    }

    /**
     * Obtiene la descripción del estado
     */
    public function getStatusDescriptionAttribute() : string
    {
        return self::STATUSES[$this->status] ?? $this->status ?? 'Sin estado';
    }

    /**
     * Total acumulado en premios ganados (bingo/trivia), calculado desde los
     * movimientos de billetera reales en vez de una columna duplicada.
     */
    public function getTotalWinningsAttribute() : float
    {
        return (float) $this->walletMovements()
            ->whereIn('type', [WalletMovement::TYPE_PRIZE, WalletMovement::TYPE_BONUS_PRIZE])
            ->where('status', WalletMovement::STATUS_COMPLETED)
            ->sum('amount');
    }

    /**
     * Obtiene los logros no vistos
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getUnseenAchievements()
    {
        return $this->achievements()->wherePivot('is_seen', false)->get();
    }

    /**
     * Agregar uno o más permisos específicos al usuario, sin expiración ni
     * motivo — usar UserPermissionService::syncSpecificPermissions() desde
     * el flujo de superadmin, que sí soporta expires_at/reason/granted_by.
     * No hace nada si el usuario ya tiene un grant activo para ese permiso
     * (evita violar el índice único user_id+permission_name+revoked_at).
     *
     * @param string|array<int, string> $permissions
     */
    public function giveSpecificPermission($permissions) : void
    {
        $names = array_unique(is_array($permissions) ? $permissions : [$permissions]);
        $existing = $this->specificPermissionGrants()->active()->whereIn('permission_name', $names)->pluck('permission_name')->all();

        foreach (array_diff($names, $existing) as $name) {
            $this->specificPermissionGrants()->create(['permission_name' => $name]);
        }

        $this->specificPermissionNamesCache = null;
    }

    /**
     * Verifica si el usuario ha desbloqueado un logro específico
     */
    public function hasAchievement(string $achievementCode) : bool
    {
        return $this->achievements()->where('code', $achievementCode)->exists();
    }

    /**
     * Determina si el usuario puede ejercer el permiso indicado, considerando
     * tanto los permisos heredados por rol (Spatie\Permission\Traits\HasPermissions,
     * ya operativo gracias al fix de roles()/hasRole() de más arriba) como los
     * permisos específicos otorgados directamente al usuario (specific_permissions,
     * usado por ej. para activar juegos concretos en un Commerce/Seller/Customer).
     *
     * Sobrescribe hasPermissionTo() del trait HasPermissions (Spatie) — de él
     * dependen hasAnyPermission(), hasAllPermissions(), checkPermissionTo() y,
     * por extensión, el helper can()/Gate::allows() de Laravel. Sobrescribir
     * aquí en el nivel más bajo evita reimplementar cada método por separado.
     *
     * @param string|int|\Spatie\Permission\Contracts\Permission|BackedEnum $permission
     * @param string|null                                                   $guardName
     */
    public function hasPermissionTo($permission, $guardName = null) : bool
    {
        if (is_string($permission) && $this->hasSpecificPermission($permission)) {
            return true;
        }

        return $this->spatieHasPermissionTo($permission, $guardName);
    }

    /**
     * Verifica si el usuario tiene un rol específico (por nombre o prefijo).
     *
     * Soporta:
     * - string: 'admin'
     * - string con coma: 'admin,commerce'
     * - array: ['admin', 'commerce']
     * - Role|iterable<Role>: instancia(s) de App\Models\Role — necesario porque
     *   Spatie\Permission\Traits\HasPermissions::hasPermissionViaRole() llama
     *   internamente $this->hasRole($permission->roles), pasando una Collection
     *   de objetos Role (no strings). Sin este caso, hasPermissionTo()/
     *   hasAnyPermission()/getAllPermissions() del trait HasRoles fallan
     *   silenciosamente para todo permiso heredado por rol, porque devuelven
     *   false en vez de lanzar un error.
     *
     * Fuente de verdad única para roles: reemplaza intencionalmente el
     * hasRole() del trait HasRoles (Spatie), que consulta model_has_roles
     * (tabla que esta app no usa). Todo middleware/gate/policy de rol debe
     * pasar por este método o por App\Services\Auth\RoleAuthorizationService,
     * nunca reimplementar la comparación de prefijos por su cuenta.
     *
     * @param string|array|\App\Models\Role|iterable $role  rol o roles a buscar
     * @param string|null                            $guard Ignorado — este sistema no distingue roles por guard.
     *                                                      Aceptado solo por compatibilidad de firma con Spatie\Permission\Traits\HasRoles::hasRole().
     */
    public function hasRole($role, ?string $guard = null) : bool
    {
        // Instancia única de Role: comparar directo por id.
        if ($role instanceof Role) {
            return $this->roles->contains('id', $role->id);
        }

        // Iterable de objetos Role (Collection, array de Role, etc.) — caso usado
        // internamente por Spatie al resolver permisos vía rol
        // (HasPermissions::hasPermissionViaRole() llama $this->hasRole($permission->roles)).
        // is_array() también es is_iterable(), así que este chequeo debe filtrar
        // por el tipo de los elementos: solo objetos Role, nunca strings.
        if (is_iterable($role) && ! is_string($role)) {
            $items = collect($role);
            if ($items->isNotEmpty() && $items->every(fn ($r) => $r instanceof Role)) {
                $roleIds = $items->pluck('id')->all();

                return $this->roles->contains(fn ($r) => in_array($r->id, $roleIds, true));
            }
        }

        // "admin,commerce" → tratar como array de nombres/prefijos
        if (is_string($role) && str_contains($role, ',')) {
            return $this->hasRole(array_map('trim', explode(',', $role)));
        }

        // Array de nombres/prefijos: ['admin', 'commerce']
        if (is_array($role)) {
            $roleLower = array_map('strtolower', $role);

            return $this->roles->contains(function($r) use ($roleLower) {
                return in_array(strtolower($r->name), $roleLower, true)
                    || in_array(strtolower((string) $r->prefix), $roleLower, true);
            });
        }

        // Caso string normal
        $roleLower = strtolower($role);

        return $this->roles->contains(function($r) use ($roleLower) {
            return strtolower($r->name) === $roleLower
                || strtolower((string) $r->prefix) === $roleLower;
        });
    }

    /**
     * Verifica si el usuario tiene un rol específico por prefijo
     *
     * @param string $prefix Prefijo del rol
     */
    public function hasRolePrefix(string $prefix) : bool
    {
        return $this->roles->contains('prefix', $prefix);
    }

    /**
     * Verificar si el usuario tiene un permiso específico (grant activo y no
     * expirado).
     */
    public function hasSpecificPermission(string $permission) : bool
    {
        return in_array($permission, $this->activeSpecificPermissionNames(), true);
    }

    public function hasTosAccepted() : bool
    {
        return $this->tos_accepted_version !== null;
    }

    /**
     * Verifica si el usuario tiene autenticación de dos factores habilitada
     */
    public function hasTwoFactorEnabled() : bool
    {
        return (bool) $this->is_two_factor_enabled;
    }

    /**
     * Verifica si el email del usuario está verificado
     */
    public function hasVerifiedEmail() : bool
    {
        return ! is_null($this->email_verified_at);
    }

    /**
     * Verifica si el usuario ya fijó un PIN de retiro. Comparar contra
     * withdrawal_pin_set_at (no solo withdrawal_pin_hash !== null) es
     * intencional: withdrawal_pin_set_at nunca se limpia salvo que se borre
     * el PIN explícitamente, así que sirve de doble confirmación aunque el
     * hash quedara vacío por un fallo parcial de escritura.
     */
    public function hasWithdrawalPin() : bool
    {
        return ! is_null($this->withdrawal_pin_hash) && ! is_null($this->withdrawal_pin_set_at);
    }

    /**
     * Verifica si el usuario está activo
     */
    public function isActive() : bool
    {
        return $this->status === 'ACTIVE';
    }

    /**
     * Verifica si el usuario está inactivo
     */
    public function isInactive() : bool
    {
        return $this->status === 'INACTIVE';
    }

    /**
     * Verifica si el usuario está pendiente de verificación
     */
    public function isPendingVerification() : bool
    {
        return $this->status === 'PENDING_VERIFICATION';
    }

    /**
     * Verifica si el usuario está suspendido
     */
    public function isSuspended() : bool
    {
        return $this->status === 'SUSPENDED';
    }

    /**
     * Marcar todos los logros como vistos
     */
    public function markAllAchievementsAsSeen() : int
    {
        return $this->achievements()->newPivotStatement()
            ->where('user_id', $this->id)
            ->where('is_seen', false)
            ->update(['is_seen' => true]);
    }

    /**
     * Usuarios referidos por este usuario
     *
     * @return HasMany<User>
     */
    public function referrals() : HasMany
    {
        return $this->hasMany(self::class, 'referred_by_user_id');
    }

    /**
     * Usuario que refirió a este usuario
     *
     * @return BelongsTo<User, User>
     */
    public function referredBy() : BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by_user_id');
    }

    /**
     * Revocar uno o más permisos específicos del usuario (marca revoked_at,
     * no elimina la fila — conserva el historial).
     *
     * @param string|array<int, string> $permissions
     */
    public function revokeSpecificPermission($permissions) : void
    {
        $names = is_array($permissions) ? $permissions : [$permissions];

        $this->specificPermissionGrants()
            ->active()
            ->whereIn('permission_name', $names)
            ->update(['revoked_at' => now(), 'revoked_reason' => UserSpecificPermissionGrant::REVOKED_REASON_MANUAL]);

        $this->specificPermissionNamesCache = null;
    }

    /**
     * Roles del usuario.
     *
     * Usa App\Models\Role (no Spatie\Permission\Models\Role): mismo registro,
     * pero App\Models\Role tiene el cast id => string via SnowflakeId. Usar el
     * modelo de Spatie aquí hidrataba el id con el cast por defecto de Eloquent
     * (int), truncando/perdiendo precisión del Snowflake y rompiendo cualquier
     * comparación estricta de id contra roles cargados por otra relación
     * (ej. Permission::roles(), que sí usa App\Models\Role).
     *
     * @return BelongsToMany<Role>
     */
    public function roles() : BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user')->withTimestamps();
    }

    /**
     * Scope para obtener solo usuarios activos
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'ACTIVE');
    }

    /**
     * Scope para obtener usuarios por país
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeByCountry($query, string $countryId)
    {
        return $query->where('country_id', $countryId);
    }

    /**
     * Scope para obtener usuarios por estado
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope para obtener usuarios con email no verificado
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeEmailNotVerified($query)
    {
        return $query->whereNull('email_verified_at');
    }

    /**
     * Scope para obtener usuarios con email verificado
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeEmailVerified($query)
    {
        return $query->whereNotNull('email_verified_at');
    }

    /**
     * Scope para excluir cuentas internas del sistema (ej. playrke_platform)
     * de listados administrativos y reportes.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeExcludeSystemAccounts($query)
    {
        return $query->where('is_system_account', false);
    }

    /**
     * Scope para obtener solo usuarios inactivos
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeInactive($query)
    {
        return $query->where('status', 'INACTIVE');
    }

    /**
     * Scope para buscar usuarios por texto
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeSearch($query, string $search)
    {
        return $query->where(function($q) use ($search) {
            $q->where('username', 'like', \App\Support\Search\SearchTerm::prefix((string) $search))
                ->orWhere('email', 'like', \App\Support\Search\SearchTerm::prefix((string) $search))
                ->orWhere('first_name', 'like', \App\Support\Search\SearchTerm::prefix((string) $search))
                ->orWhere('last_name', 'like', \App\Support\Search\SearchTerm::prefix((string) $search));
        });
    }

    /**
     * Scope para obtener usuarios con rol específico
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithRole($query, string $roleName)
    {
        return $query->whereHas('roles', function($q) use ($roleName) {
            $q->where('name', $roleName);
        });
    }

    /**
     * Vendedor asociado (si rol seller)
     *
     * @return HasOne<Seller>
     */
    public function seller() : HasOne
    {
        return $this->hasOne(Seller::class, 'user_id');
    }

    /** Verificación de correo en cola. */
    public function sendEmailVerificationNotification() : void
    {
        $this->notify(new \App\Notifications\QueuedVerifyEmail);
    }

    /** Recuperación de contraseña en cola (no bloquea la petición ni delata si el SMTP falla). */
    public function sendPasswordResetNotification($token) : void
    {
        $this->notify(new \App\Notifications\QueuedResetPassword($token));
    }

    /**
     * Grants de permisos específicos del usuario (histórico completo,
     * incluye revocados/expirados) — usar activeSpecificPermissionNames()
     * para el chequeo de autorización, esta relación es para el modal de
     * gestión y la auditoría.
     */
    public function specificPermissionGrants() : HasMany
    {
        return $this->hasMany(UserSpecificPermissionGrant::class, 'user_id');
    }

    /**
     * Sucursal asociada (si rol subsidiary)
     *
     * @return HasOne<Subsidiary>
     */
    public function subsidiary() : HasOne
    {
        return $this->hasOne(Subsidiary::class, 'user_id');
    }

    /**
     * Zona horaria del usuario
     *
     * @return BelongsTo<\App\Models\TimeZone, self>
     */
    public function timeZone() : BelongsTo
    {
        return $this->belongsTo(\App\Models\TimeZone::class, 'time_zone_id');
    }

    public function tosNeedsRenewal(?string $currentVersion) : bool
    {
        if ($currentVersion === null) {
            return false;
        }

        return $this->tos_accepted_version !== $currentVersion;
    }

    /**
     * Tesorero asociado (si rol treasurer)
     *
     * @return HasOne<Treasurer>
     */
    public function treasurer() : HasOne
    {
        return $this->hasOne(Treasurer::class, 'user_id');
    }

    /**
     * Logros desbloqueados del usuario
     *
     * @return BelongsToMany<Achievement>
     */
    public function unlockedAchievements() : BelongsToMany
    {
        return $this->achievements();
    }

    /**
     * Nivel y experiencia del usuario
     *
     * @return HasOne<UserLevel>
     */
    public function userLevel() : HasOne
    {
        return $this->hasOne(UserLevel::class);
    }

    /**
     * Obtiene el wallet de una moneda específica
     *
     * @param string $currencyCode Código ISO de la moneda
     */
    public function walletByCurrency(string $currencyCode) : ?Wallet
    {
        return $this->wallets()->whereHas('currency', fn ($q) => $q->where('iso_code', $currencyCode))->first();
    }

    /**
     * Movimientos de billetera del usuario (depósitos, retiros, premios, etc.)
     *
     * @return HasMany<WalletMovement>
     */
    public function walletMovements() : HasMany
    {
        return $this->hasMany(WalletMovement::class, 'user_id');
    }

    /**
     * Wallets del usuario
     *
     * @return HasMany<Wallet>
     */
    public function wallets() : HasMany
    {
        return $this->hasMany(Wallet::class, 'user_id');
    }

    /**
     * Nombres de permiso con grant activo (revoked_at null y no expirado),
     * memoizados en la instancia — hasPermissionTo() puede llamarse decenas
     * de veces en el mismo request (cada can()/@can), así que esto evita una
     * query por chequeo. No se cachea entre requests (a diferencia de
     * MovementType::catalog()) porque otorgar/revocar debe reflejarse de
     * inmediato sin depender de invalidar una cache key por usuario.
     *
     * @return array<int, string>
     */
    private function activeSpecificPermissionNames() : array
    {
        if ($this->specificPermissionNamesCache === null) {
            $this->specificPermissionNamesCache = $this->specificPermissionGrants()
                ->active()
                ->where(function($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->pluck('permission_name')
                ->all();
        }

        return $this->specificPermissionNamesCache;
    }
}
