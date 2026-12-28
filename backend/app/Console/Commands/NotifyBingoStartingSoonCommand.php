<?php

namespace App\Console\Commands;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Services\Commands\CommandService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class NotifyBingoStartingSoonCommand extends Command
{
    protected $description = 'Avisa a quien tiene cartones que una sala de bingo programada empieza en pocos minutos';
    protected $signature = 'bingo:notify-starting-soon';

    public function handle(NotificationService $notifications) : void
    {
        $status = 'SUCCESS';

        try {
            $sent = $this->notify($notifications);
            $output = "Avisos de inicio de bingo enviados: {$sent}.";
            $this->info($output);
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error al ejecutar la tarea: %s en archivo %s línea %d', $e->getMessage(), $e->getFile(), $e->getLine());
            $this->error($output);
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }
    }

    /** Un solo aviso por sala y jugador (la clave de caché evita repetirlo en cada minuto). Quien silenció el tipo no lo recibe. */
    public function notify(NotificationService $notifications) : int
    {
        $window = (int) config('bingo.start_reminder_minutes', 10);
        if ($window <= 0) {
            return 0;
        }

        $now = time();
        $rooms = BingoRoom::query()
            ->whereHas('status', fn ($q) => $q->where('code', 'ACTIVE'))
            ->whereHas('config', fn ($q) => $q->whereNotNull('unix_date')->where('unix_date', '>', $now)->where('unix_date', '<=', $now + $window * 60))
            ->with('config:id,room_id,unix_date')
            ->get(['id', 'uuid_code']);

        $sent = 0;
        foreach ($rooms as $room) {
            $minutes = max(1, (int) ceil(((int) $room->config->unix_date - $now) / 60));
            $userIds = BingoRoomUser::query()->where('room_id', (string) $room->id)
                ->whereIn('role', [BingoRoomUser::ROLE_PLAYER, BingoRoomUser::ROLE_PLAYER_SELLER])
                ->whereNotNull('user_id')
                ->whereIn('id', BingoCard::query()->where('room_id', (string) $room->id)->where('status', BingoCard::STATUS_ACTIVE)->whereNotNull('room_user_id')->select('room_user_id'))
                ->pluck('user_id');

            $keys = [];
            foreach ($userIds as $userId) {
                $keys[(string) $userId] = "bingo:soon:{$room->id}:{$userId}";
            }
            $already = $keys === [] ? [] : Cache::many(array_values($keys));

            $marked = [];
            foreach ($keys as $userId => $key) {
                if (($already[$key] ?? null) !== null) {
                    continue;
                }

                $notifications->createBingoStartingSoonNotification($userId, (string) $room->uuid_code, $minutes, (string) $room->id);
                $marked[$key] = 1;
                $sent++;
            }

            if ($marked !== []) {
                Cache::putMany($marked, 3600);
            }
        }

        return $sent;
    }
}
