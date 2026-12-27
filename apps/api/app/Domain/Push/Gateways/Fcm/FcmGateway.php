<?php

namespace App\Domain\Push\Gateways\Fcm;

use App\Domain\Push\NextStop\NextStop;
use App\Domain\Push\PushGateway;
use App\Domain\Push\PushMessage;
use App\Domain\Push\PushResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Brána Androidu: překládá {@see PushMessage} do tvaru FCM HTTP v1. `collapseKey` je `collapse_key`
 * a `tag` oznámení, takže novější oznámení nahradí starší. Akce jdou jako JSON v datech, aplikace
 * je vykreslí (TODO(#20)). Přístupový token OAuth dodá zakladatel do konfigurace; bez ní se nic nevolá.
 *
 * Další zastávka je datová zpráva `next_stop` bez oznámení: trvalou notifikaci z ní vykreslí aplikace (TODO(#328));
 * zpráva bez faktů termínu ji ruší.
 */
final readonly class FcmGateway implements PushGateway
{
    public function name(): string
    {
        return 'android';
    }

    public function configured(): bool
    {
        return self::config() !== null;
    }

    public function send(PushMessage $message, string $token): PushResult
    {
        return self::post(self::payload($message, $token));
    }

    public function nextStopNeedsNotifications(): bool
    {
        return true;
    }

    public function nextStop(array $device, ?NextStop $stop): ?array
    {
        $token = $device['push_token'];
        $key = $stop?->key();
        if ($token === null || $device['next_stop_sent'] === $key) {
            return null;
        }
        $data = ['type' => 'next_stop', ...($stop?->data() ?? [])];

        return match (self::post(['token' => $token, 'data' => $data, 'android' => ['priority' => 'high', 'collapse_key' => 'next_stop']])) {
            PushResult::Sent => ['next_stop_sent' => $key],
            PushResult::InvalidToken => ['push_token' => null],
            default => null,
        };
    }

    /** @return array{host: string, project: string, authorization: string}|null `null` = chybí klíče */
    private static function config(): ?array
    {
        $host = config('push.fcm.host');
        $project = config('push.fcm.project');
        $authorization = config('push.fcm.authorization');
        if (! is_string($host) || ! is_string($project) || $project === '' || ! is_string($authorization) || $authorization === '') {
            return null;
        }

        return ['host' => $host, 'project' => $project, 'authorization' => $authorization];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function post(array $payload): PushResult
    {
        $config = self::config();
        if ($config === null) {
            return PushResult::Unconfigured;
        }
        ['host' => $host, 'project' => $project, 'authorization' => $authorization] = $config;

        try {
            $response = Http::timeout(10)->connectTimeout(5)->withHeaders(['authorization' => $authorization])->asJson()
                ->post(rtrim($host, '/').'/v1/projects/'.rawurlencode($project).'/messages:send', ['message' => $payload]);
        } catch (ConnectionException) {
            return PushResult::Failed;
        }

        if ($response->successful()) {
            return PushResult::Sent;
        }

        /** @var list<array<string, mixed>> $details */
        $details = $response->json('error.details') ?? [];
        // Token je neplatný jen tam, kde to FCM říká výslovně: 404 UNREGISTERED, nebo 400 s chybou pole `message.token`.
        // 404 bez UNREGISTERED je třeba špatný projekt (chyba konfigurace) a tokeny se kvůli ní nemažou.
        if (($response->status() === 404 && in_array('UNREGISTERED', array_column($details, 'errorCode'), true)) || self::tokenViolation($response->status(), $details)) {
            return PushResult::InvalidToken;
        }
        Log::warning('FCM odeslání odmítlo.', ['status' => $response->status(), 'error_status' => $response->json('error.status')]);

        return PushResult::Failed;
    }

    /**
     * @param  list<array<string, mixed>>  $details
     */
    private static function tokenViolation(int $status, array $details): bool
    {
        if ($status !== 400) {
            return false;
        }
        foreach ($details as $detail) {
            $violations = is_array($detail['fieldViolations'] ?? null) ? $detail['fieldViolations'] : [];
            if (in_array('message.token', array_column($violations, 'field'), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(PushMessage $message, string $token): array
    {
        return [
            'token' => $token,
            'notification' => ['title' => $message->title, 'body' => $message->body],
            'data' => [
                ...$message->data,
                ...($message->category === '' ? [] : ['category' => $message->category]),
                'actions' => json_encode($message->actions, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ],
            ...($message->collapseKey === '' ? [] : ['android' => ['collapse_key' => $message->collapseKey, 'notification' => ['tag' => $message->collapseKey]]]),
        ];
    }
}
