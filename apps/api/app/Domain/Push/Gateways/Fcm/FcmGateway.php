<?php

namespace App\Domain\Push\Gateways\Fcm;

use App\Domain\Push\PushGateway;
use App\Domain\Push\PushMessage;
use App\Domain\Push\PushResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Brána Androidu: překládá {@see PushMessage} do tvaru FCM HTTP v1. `collapseKey` je `collapse_key`
 * a `tag` oznámení, takže novější oznámení nahradí starší. Akce jdou jako JSON v datech, aplikace
 * je vykreslí (TODO(#20)). Přístupový token OAuth dodá zakladatel do konfigurace; bez ní se nic nevolá.
 */
final readonly class FcmGateway implements PushGateway
{
    public function name(): string
    {
        return 'android';
    }

    public function send(PushMessage $message, string $token): PushResult
    {
        $host = config('push.fcm.host');
        $project = config('push.fcm.project');
        $authorization = config('push.fcm.authorization');
        if (! is_string($host) || ! is_string($project) || $project === '' || ! is_string($authorization) || $authorization === '') {
            return PushResult::Unconfigured;
        }

        try {
            $response = Http::withHeaders(['authorization' => $authorization])->asJson()
                ->post(rtrim($host, '/').'/v1/projects/'.rawurlencode($project).'/messages:send', ['message' => self::payload($message, $token)]);
        } catch (ConnectionException) {
            return PushResult::Failed;
        }

        if ($response->successful()) {
            return PushResult::Sent;
        }

        return $response->status() === 404 || $response->json('error.status') === 'NOT_FOUND'
            ? PushResult::InvalidToken
            : PushResult::Failed;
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
                'category' => $message->category,
                'actions' => json_encode($message->actions, JSON_THROW_ON_ERROR),
            ],
            'android' => [
                'collapse_key' => $message->collapseKey,
                'notification' => ['tag' => $message->collapseKey],
            ],
        ];
    }
}
