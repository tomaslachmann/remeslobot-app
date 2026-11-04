<?php

namespace App\Domain\Conversation\Stream\Gateway;

use App\Domain\Conversation\Stream\ConversationStream;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stream přes gateway (ADR 0034): zprávu pošle interním požadavkem
 * `POST {GATEWAY_URL}/internal/conversation/{firma}/{uživatel}` se sdíleným tajemstvím a gateway
 * ji předá otevřeným spojením aplikací uživatele. Krátký timeout: tah na gateway nečeká déle než
 * {@see self::TIMEOUT} na jedno předání a relé tahu po selhání nebo pomalém předání umlkne.
 */
final readonly class GatewayStream implements ConversationStream
{
    /** Kolik sekund nejvýš čeká jedno předání (moje volba, implementace; gateway je ve stejné síti). */
    public const float TIMEOUT = 0.2;

    public function __construct(
        private string $url,
        #[\SensitiveParameter] private string $secret,
    ) {}

    public function publish(string $companyId, string $userId, array $message): bool
    {
        try {
            $response = Http::connectTimeout(self::TIMEOUT)->timeout(self::TIMEOUT)->withToken($this->secret)->acceptJson()
                ->post(rtrim($this->url, '/').'/internal/conversation/'.rawurlencode(strtolower($companyId)).'/'.rawurlencode(strtolower($userId)), $message);

            if ($response->successful()) {
                return true;
            }
            Log::warning('Gateway zprávu streamu nepřevzala.', ['status' => $response->status()]);
        } catch (Throwable $e) {
            Log::warning('Gateway pro stream rozhovoru neodpovídá.', ['error' => $e->getMessage()]);
        }

        return false;
    }
}
