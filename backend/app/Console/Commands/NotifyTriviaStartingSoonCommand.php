<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Services\Commands\CommandService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class NotifyTriviaStartingSoonCommand extends Command
{
    protected $description = 'Avisa a los inscritos que una sala de trivia programada empieza en pocos minutos';
    protected $signature = 'trivia:notify-starting-soon';

    public function handle(NotificationService $notifications) : void
    {
        $status = 'SUCCESS';

        try {
            $sent = $this->notify($notifications);
            $output = "Avisos de inicio de trivia enviados: {$sent}.";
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

    /** Un solo aviso por sala y jugador (la clave de caché evita repetirlo en cada minuto). */
    public function notify(NotificationService $notifications) : int
    {
        $window = (int) config('telegram.starting_soon_minutes', 10);
        $rooms = TriviaRoom::where('status', 'waiting')->whereNotNull('scheduled_at')
            ->where('scheduled_at', '>', now())->where('scheduled_at', '<=', now()->addMinutes($window))->get();

        $sent = 0;
        foreach ($rooms as $room) {
            $minutes = max(1, (int) ceil(now()->diffInSeconds($room->scheduled_at) / 60));
            $userIds = DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', (string) $room->id)
                ->whereNull('deleted_at')->whereIn('status', ['confirmed', 'registered'])->pluck('user_id');

            // Una lectura (no un Cache::add por jugador y por minuto) para saber a quién ya se avisó.
            $keys = [];
            foreach ($userIds as $userId) {
                $keys[(string) $userId] = "trivia:soon:{$room->id}:{$userId}";
            }
            $already = $keys === [] ? [] : Cache::many(array_values($keys));

            $marked = [];
            foreach ($keys as $userId => $key) {
                if (($already[$key] ?? null) !== null) {
                    continue;
                }

                $notifications->createTriviaStartingSoonNotification($userId, (string) $room->title, (string) $room->code, $minutes);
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
