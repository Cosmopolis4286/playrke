<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Modelo Game refactorizado
 *
 * Solo contiene:
 * - Configuración de la tabla y propiedades
 * - Boot methods para Snowflake
 * - Accessors y Mutators si es necesario
 * - Scopes útiles
 *
 * NOTA: Las consultas complejas se han movido a GameRepository
 */
class Game extends Model
{
    use \App\Traits\SnowflakeId;
    public $incrementing = false;

    // ========================
    // Casting de tipos
    // ========================
    protected $casts = [
        'id' => 'string',
        'name' => 'string',
        'status' => 'string',
    ];

    // ========================
    // Campos asignables
    // ========================
    protected $fillable = [
        'name',
        'status',
    ];
    protected $keyType = 'string';
    protected $primaryKey = 'id';

    // ========================
    // Configuración de la tabla
    // ========================
    protected $table = 'games';

    /**
     * Obtener un valor específico de un juego por su nombre
     *
     * @param string $name   Nombre del juego
     * @param string $column Columna a obtener
     */
    public static function getValueByName(string $name, string $column) : mixed
    {
        return static::where('name', strtoupper($name))->value($column);
    }

    /**
     * Obtener nombre para mostrar
     */
    public function getDisplayNameAttribute() : string
    {
        return $this->name;
    }

    // ========================
    // Accessors
    // ========================

    /**
     * Verificar si el juego está activo
     */
    public function getIsActiveAttribute() : bool
    {
        return $this->status === 'ACTIVE';
    }

    /**
     * Verificar si el juego está disponible (activo)
     */
    public function getIsAvailableAttribute() : bool
    {
        return $this->status === 'ACTIVE';
    }

    /**
     * Verificar si el juego está inactivo
     */
    public function getIsInactiveAttribute() : bool
    {
        return $this->status === 'INACTIVE';
    }

    /**
     * Verificar si el juego está en mantenimiento
     */
    public function getIsInMaintenanceAttribute() : bool
    {
        return $this->status === 'MAINTENANCE';
    }

    /**
     * Obtener clase CSS según el estado
     */
    public function getStatusClassAttribute() : string
    {
        return match ($this->status) {
            'ACTIVE' => 'text-green-600',
            'INACTIVE' => 'text-red-600',
            'MAINTENANCE' => 'text-yellow-600',
            default => 'text-gray-600',
        };
    }

    /**
     * Obtener texto del estado en español
     */
    public function getStatusTextAttribute() : string
    {
        return match ($this->status) {
            'ACTIVE' => 'Activo',
            'INACTIVE' => 'Inactivo',
            'MAINTENANCE' => 'Mantenimiento',
            default => 'Desconocido',
        };
    }

    // ========================
    // Scopes útiles
    // ========================

    /**
     * Scope para juegos activos
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'ACTIVE');
    }

    /**
     * Scope para juegos disponibles (activos)
     */
    public function scopeAvailable($query)
    {
        return $query->where('status', 'ACTIVE');
    }

    /**
     * Scope para buscar por nombre
     */
    public function scopeByName($query, string $name)
    {
        return $query->where('name', 'like', \App\Support\Search\SearchTerm::contains((string) $name));
    }

    /**
     * Scope para buscar por estado
     */
    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', strtoupper($status));
    }

    /**
     * Scope para juegos inactivos
     */
    public function scopeInactive($query)
    {
        return $query->where('status', 'INACTIVE');
    }

    /**
     * Scope para juegos en mantenimiento
     */
    public function scopeInMaintenance($query)
    {
        return $query->where('status', 'MAINTENANCE');
    }

    /**
     * Scope para ordenar por nombre
     */
    public function scopeOrderedByName($query)
    {
        return $query->orderBy('name');
    }
}
