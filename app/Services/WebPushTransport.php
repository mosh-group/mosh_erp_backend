<?php

namespace App\Services;

use App\Models\WebPushSubscription;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class WebPushTransport
{
    private ?WebPush $sender = null;

    /** @return 'sent'|'expired'|'retry' */
    public function send(WebPushSubscription $device, array $payload): string
    {
        if (!WebPushSubscription::allowsEndpoint($device->endpoint)) {
            return 'expired';
        }

        $factory = new HttpFactory();
        $this->sender ??= new WebPush([
            'VAPID' => [
                'subject' => config('web_push.subject'),
                'publicKey' => config('web_push.public_key'),
                'privateKey' => config('web_push.private_key'),
            ],
        ], ['TTL' => 300, 'urgency' => 'high'], new Client([
            'connect_timeout' => 3, 'timeout' => 6, 'allow_redirects' => false,
        ]), $factory, $factory);

        $subscription = Subscription::create([
            'endpoint' => $device->endpoint,
            'keys' => ['p256dh' => $device->public_key, 'auth' => $device->auth_token],
            'contentEncoding' => 'aes128gcm',
        ]);
        $report = $this->sender->sendOneNotification($subscription, json_encode($payload, JSON_THROW_ON_ERROR));

        if ($report->isSuccess()) return 'sent';
        return $report->isSubscriptionExpired() ? 'expired' : 'retry';
    }
}
