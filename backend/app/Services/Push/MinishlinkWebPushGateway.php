<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use Illuminate\Support\Collection;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

final class MinishlinkWebPushGateway implements WebPushGateway
{
    public function configured() : bool
    {
        return filled(config('webpush.public_key')) && filled(config('webpush.private_key'));
    }

    public function send(Collection $subscriptions, array $payload) : array
    {
        $results = [];
        if (! $this->configured() || $subscriptions->isEmpty()) {
            return $results;
        }

        $push = new WebPush(['VAPID' => [
            'subject' => (string) config('webpush.subject'),
            'publicKey' => (string) config('webpush.public_key'),
            'privateKey' => (string) config('webpush.private_key'),
        ]], ['TTL' => (int) config('webpush.ttl_seconds', 3600)]);

        $byEndpoint = [];
        foreach ($subscriptions as $sub) {
            /** @var PushSubscription $sub */
            $byEndpoint[$sub->endpoint] = (int) $sub->id;
            try {
                $push->queueNotification(
                    Subscription::create(['endpoint' => $sub->endpoint, 'publicKey' => $sub->p256dh, 'authToken' => $sub->auth, 'contentEncoding' => 'aes128gcm']),
                    json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                );
            } catch (Throwable $e) {
                $results[(int) $sub->id] = ['ok' => false, 'expired' => false, 'reason' => mb_substr($e->getMessage(), 0, 200)];
            }
        }

        foreach ($push->flush() as $report) {
            $id = $byEndpoint[$report->getEndpoint()] ?? null;
            if ($id !== null) {
                $results[$id] = ['ok' => $report->isSuccess(), 'expired' => $report->isSubscriptionExpired(), 'reason' => $report->isSuccess() ? null : mb_substr((string) $report->getReason(), 0, 200)];
            }
        }

        return $results;
    }
}
