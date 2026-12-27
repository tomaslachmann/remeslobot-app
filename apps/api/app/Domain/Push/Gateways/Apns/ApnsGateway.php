<?php

namespace App\Domain\Push\Gateways\Apns;

use App\Domain\Push\NextStop\NextStop;
use App\Domain\Push\PushGateway;
use App\Domain\Push\PushMessage;
use App\Domain\Push\PushResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Brána iOS: překládá {@see PushMessage} do tvaru APNs a posílá HTTP/2 na provider API.
 * `collapseKey` je `apns-collapse-id` (nejvýš 64 bajtů) a `thread-id`. Podpis tokenu (JWT z klíče .p8)
 * dodá zakladatel do konfigurace (TODO(#20)); bez konfigurace se nic nevolá.
 *
 * Další zastávka jde živou aktivitou ({@see LiveActivity}) ve tvaru, který čte `expo-widgets`: jméno aktivity
 * a její vlastnosti jako JSON.
 */
final readonly class ApnsGateway implements PushGateway
{
    /** Jméno živé aktivity, pod kterým ji aplikace zakládá (`createLiveActivity`, TODO(#327)). */
    public const string ACTIVITY = 'NextStop';

    /** Nadpis upozornění, kterým iOS dovolí spustit aktivitu ze serveru. */
    public const string START_TITLE = 'Další zastávka';

    public function name(): string
    {
        return 'ios';
    }

    public function configured(): bool
    {
        return self::config() !== null;
    }

    public function send(PushMessage $message, string $token): PushResult
    {
        return self::post($token, 'alert', self::headers($message), self::payload($message));
    }

    /**
     * Živá aktivita má vlastní tokeny i vypínač v systému. TODO(#327): start token poslat až po výslovném povolení
     * v aplikaci, spuštění ze serveru nese viditelné upozornění s adresou.
     */
    public function nextStopNeedsNotifications(): bool
    {
        return false;
    }

    public function nextStop(array $device, ?NextStop $stop): ?array
    {
        return LiveActivity::sync($device, $stop, fn (string $token, string $event, ?NextStop $stop) => self::post($token, 'liveactivity', ['apns-expiration' => (string) self::expiresAt($stop)], self::activity($event, $stop)));
    }

    /** @return array{host: string, topic: string, authorization: string}|null `null` = chybí klíče */
    private static function config(): ?array
    {
        $host = config('push.apns.host');
        $topic = config('push.apns.topic');
        $authorization = config('push.apns.authorization');
        if (! is_string($host) || ! is_string($topic) || $topic === '' || ! is_string($authorization) || $authorization === '') {
            return null;
        }

        return ['host' => $host, 'topic' => $topic, 'authorization' => $authorization];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $payload
     */
    private static function post(string $token, string $type, array $headers, array $payload): PushResult
    {
        $config = self::config();
        if ($config === null) {
            return PushResult::Unconfigured;
        }
        ['host' => $host, 'topic' => $topic, 'authorization' => $authorization] = $config;

        try {
            $response = Http::withOptions(['version' => 2.0])->timeout(10)->connectTimeout(5)->withHeaders([
                'authorization' => $authorization,
                'apns-topic' => $type === 'liveactivity' ? $topic.'.push-type.liveactivity' : $topic,
                'apns-push-type' => $type,
                'apns-priority' => '10',
                ...$headers,
            ])->asJson()->post(rtrim($host, '/').'/3/device/'.rawurlencode($token), $payload);
        } catch (ConnectionException) {
            return PushResult::Failed;
        }

        if ($response->successful()) {
            return PushResult::Sent;
        }

        // Jen 410 je jednoznačně „zařízení se odhlásilo“. BadDeviceToken a DeviceTokenNotForTopic vrací APNs i při záměně
        // sandboxu a produkce nebo špatném topicu: to je chyba konfigurace a tokeny se kvůli ní nemažou.
        if ($response->status() === 410) {
            return PushResult::InvalidToken;
        }
        Log::warning('APNs odeslání odmítlo.', ['status' => $response->status(), 'reason' => $response->json('reason')]);

        return PushResult::Failed;
    }

    /**
     * Dokdy má APNs zprávu vypnutému telefonu doručovat: zastávka platí do konce termínu, ukončení, dokud iOS nechá
     * aktivitu na obrazovce (8 hodin běhu a 4 po něm).
     */
    private static function expiresAt(?NextStop $stop): int
    {
        return ($stop !== null ? CarbonImmutable::parse($stop->endsAt) : CarbonImmutable::now()->addHours(12))->getTimestamp();
    }

    /**
     * @return array<string, mixed>
     */
    private static function activity(string $event, ?NextStop $stop): array
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $aps = [
            'timestamp' => $now,
            'event' => $event,
            'content-state' => ['name' => self::ACTIVITY, 'props' => json_encode((object) ($stop?->data() ?? []), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)],
        ];
        if ($event === 'end') {
            $aps['dismissal-date'] = $now;
        }
        if ($stop !== null) {
            $aps['stale-date'] = self::expiresAt($stop);
        }
        if ($event === 'start' && $stop !== null) {
            $aps += [
                'attributes-type' => 'LiveActivityAttributes',
                'attributes' => (object) [],
                'input-push-token' => 1,
                'alert' => ['title' => self::START_TITLE, 'body' => implode(' · ', array_filter([$stop->time(), $stop->customer ?? $stop->job, $stop->place]))],
            ];
        }

        return ['aps' => $aps];
    }

    /**
     * @return array<string, string>
     */
    private static function headers(PushMessage $message): array
    {
        // Limit 64 bajtů (ne znaků); klíče jsou ASCII.
        return $message->collapseKey === '' ? [] : ['apns-collapse-id' => substr($message->collapseKey, 0, 64)];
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
                ...($message->category === '' ? [] : ['category' => $message->category]),
                ...($message->collapseKey === '' ? [] : ['thread-id' => $message->collapseKey]),
            ],
            'actions' => $message->actions,
            'data' => (object) $message->data,
        ];
    }
}
