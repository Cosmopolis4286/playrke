# Base de datos: cómo ver qué va lento

Qué hay para medir y cómo usarlo. Nada de esto cambia consultas: solo las hace visibles.

## 1. La aplicación (Laravel)

Configurable en `backend/config/ops.php` (variables en `.env`). Todo se apaga con `0` / `off`.

| Variable | Defecto | Qué hace |
|---|---|---|
| `DB_SLOW_QUERY_MS` | 500 | Cada consulta que tarde al menos esto deja en el log `[db] Consulta lenta` con el SQL, la conexión, los ms y el origen (ruta o comando). |
| `DB_MAX_QUERIES_PER_UNIT` | 150 | Una **petición HTTP** con más consultas que esto deja `[db] Demasiadas consultas…` (señal típica de N+1). No aplica a jobs ni comandos: un sorteo legítimamente hace muchas. |
| `DB_LAZY_LOADING_MODE` | `log` en local, `off` en el resto | `log` avisa de cargas perezosas (N+1) sin lanzar excepción. |

**Privacidad:** el log guarda el SQL con `?`, nunca los valores enlazados (correos, teléfonos, importes). Para ver valores hay que reproducir la consulta a mano.

Buscar en el log: `grep "\[db\]" storage/logs/laravel.log` (o `docker logs playrke_php | grep "\[db\]"`).

## 2. MySQL

`docker-compose.prod.yml` activa el log de consultas lentas (`MYSQL_LONG_QUERY_TIME`, 0,5 s por defecto), que se escribe en `/var/lib/mysql/slow.log` dentro del volumen de datos.

```bash
docker exec playrke_mysql mysqldumpslow -s t -t 10 /var/lib/mysql/slow.log
```

Las 10 consultas que más tiempo total acumulan. Para vaciar el archivo (crece con el tiempo): `docker exec playrke_mysql mysql -uroot -p -e "FLUSH SLOW LOGS"`.

## 3. PostgreSQL (Trivia / Stop)

- Las sentencias de más de `POSTGRES_LOG_MIN_DURATION_MS` (500) salen en `docker logs playrke_postgres`.
- `pg_stat_statements` queda precargado. **Una sola vez tras desplegar**, créala en la base de Trivia:

```bash
docker exec playrke_postgres psql -U "$DB_TRIVIA_USERNAME" -d "$DB_TRIVIA_DATABASE" -c "CREATE EXTENSION IF NOT EXISTS pg_stat_statements;"
docker exec playrke_postgres psql -U "$DB_TRIVIA_USERNAME" -d "$DB_TRIVIA_DATABASE" -c "SELECT calls, round(total_exec_time) AS ms_total, round(mean_exec_time) AS ms_medio, left(query, 90) FROM pg_stat_statements ORDER BY total_exec_time DESC LIMIT 10;"
```

Cambiar `shared_preload_libraries` exige **reiniciar** el contenedor de PostgreSQL (una vez).

## 4. Índices que sobran

```bash
php artisan db:index-report                              # MySQL
php artisan db:index-report --connection=pgsql_trivia    # PostgreSQL
```

- **Redundantes** (MySQL): otro índice ya cubre al primero. Es un hecho de la estructura, no depende del uso.
- **Sin uso**: depende del tiempo que lleve el servidor encendido; el comando avisa si lleva menos de 7 días. No borres nada con menos de una semana de tráfico real, ni claves únicas.

Es solo un informe: borrar un índice se hace en una migración revisada aparte.

## 5. Filtros por fecha que usan índice

`whereDate`, `whereYear` y `whereMonth` envuelven la columna en una función y MySQL/PostgreSQL dejan de usar su índice. Usa en su lugar los filtros de `App\Support\Database\DateFilters`, que comparan contra el rango del día o mes: `whereOnDay`, `whereFromDay`, `whereUntilDay`, `whereInMonth`. Dan las mismas filas (hay pruebas de equivalencia). Medido con 1 000 000 de filas: ~165 ms con `whereDate` frente a ~15 ms con rango.

No sirven para agrupar (`GROUP BY DATE(created_at)`): ahí la función es necesaria y lo que importa es acotar antes con un rango.
