<?php

namespace App\Http\Controllers\Push;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\Push\WebPushGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Suscripciones Web Push del usuario autenticado (un registro por navegador). */
final class PushSubscriptionController extends Controller
{
    public function __construct(private readonly WebPushGateway $gateway)
    {
    }

    /** DELETE /push — quita este navegador. */
    public function destroy(Request $request) : JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required|string|max:500']);
        PushSubscription::where('user_id', $request->user()->id)->where('endpoint_hash', PushSubscription::hashEndpoint($data['endpoint']))->delete();

        return $this->status($request);
    }

    /** GET /push */
    public function status(Request $request) : JsonResponse
    {
        $count = PushSubscription::where('user_id', $request->user()->id)->count();

        return response()->json([
            'available' => $this->gateway->configured(),
            'public_key' => $this->gateway->configured() ? (string) config('webpush.public_key') : null,
            'devices' => $count,
        ]);
    }

    /** POST /push — registra (o actualiza) este navegador. */
    public function store(Request $request) : JsonResponse
    {
        if (! $this->gateway->configured()) {
            return response()->json(['success' => false, 'message' => 'Las notificaciones push no están disponibles.'], 503);
        }

        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:500', 'url:https'],
            'keys.p256dh' => 'required|string|max:255',
            'keys.auth' => 'required|string|max:100',
        ]);

        if (! $this->allowedEndpoint($data['endpoint'])) {
            return response()->json(['success' => false, 'message' => 'Servicio de notificaciones no admitido.'], 422);
        }

        $user = $request->user();
        PushSubscription::updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashEndpoint($data['endpoint'])],
            [
                'user_id' => $user->id,
                'endpoint' => $data['endpoint'],
                'p256dh' => $data['keys']['p256dh'],
                'auth' => $data['keys']['auth'],
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'failures' => 0,
            ],
        );

        // Tope de navegadores por usuario: se conservan los más recientes.
        $max = max(1, (int) config('webpush.max_devices_per_user', 5));
        $stale = PushSubscription::where('user_id', $user->id)->orderByDesc('updated_at')->orderByDesc('id')->skip($max)->take(100)->pluck('id');
        if ($stale->isNotEmpty()) {
            PushSubscription::whereIn('id', $stale)->delete();
        }

        return $this->status($request);
    }

    /** Solo https, puerto 443 y un servicio push conocido (config/webpush.php). */
    private function allowedEndpoint(string $endpoint) : bool
    {
        $parts = parse_url($endpoint);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['port'] ?? 443) !== 443 || isset($parts['user']) || $host === '') {
            return false;
        }

        foreach ((array) config('webpush.allowed_hosts', []) as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }
}
