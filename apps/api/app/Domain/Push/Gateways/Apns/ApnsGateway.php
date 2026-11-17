<?php

namespace App\Domain\Push\Gateways\Apns;

use App\Domain\Push\PushGateway;
use App\Domain\Push\PushMessage;
use App\Domain\Push\PushResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Brána iOS: překládá {@see PushMessage} do tvaru APNs a posílá HTTP/2 na provider API.
 * `collapseKey` je `apns-collapse-id` (nejvýš 64 bajtů) a `thread-id`. Podpis tokenu (JWT z klíče .p8)
 * dodá zakladatel do konfigurace (TODO(#20)); bez konfigurace se nic nevolá.
 */
final readonly class ApnsGateway implements PushGateway
{
    public function name(): string
    {
        return 'ios';
    }

    public function send(PushMessage $message, string $token): PushResult
    {
        $host = config('push.apns.host');
        $topic = config('push.apns.topic');
        $authorization = config('push.apns.authorization');
        if (! is_string($host) || ! is_string($topic) || $topic === '' || ! is_string($authorization) || $authorization === '') {
            return PushResult::Unconfigured;
        }

        try {
            $response = Http::withOptions(['version' => 2.0])->withHeaders([
                'authorization' => $authorization,
                'apns-topic' => $topic,
                'apns-push-type' => 'alert',
                'apns-collapse-id' => substr($message->collapseKey, 0, 64),
            ])->asJson()->post(rtrim($host, '/').'/3/device/'.rawurlencode($token), self::payload($message));
        } catch (ConnectionException) {
            return PushResult::Failed;
        }

        if ($response->successful()) {
            return PushResult::Sent;
        }

        return $response->status() === 410 || in_array($response->json('reason'), ['BadDeviceToken', 'Unregistered', 'DeviceTokenNotForTopic'], true)
            ? PushResult::InvalidToken
            : PushResult::Failed;
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(PushMessage $message): array
    {
        return [
            'aps' => [
                'alert' => ['title' => $message->title, 'body' => $message->body],
                'sound' => 'default',
                'category' => $message->category,
                'thread-id' => $message->collapseKey,
            ],
            'actions' => $message->actions,
            'data' => $message->data,
        ];
    }
}
