<?php

namespace App\Domain\Conversation\Stream\Gateway;

use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\Off\StreamOff;
use InvalidArgumentException;

/**
 * Stream podle konfigurace (`services.gateway`): bez adresy gateway je vypnutý a aplikace dočte
 * rozhovor po kurzoru (#219). Adresa bez sdíleného tajemství je chyba konfigurace, ne tiché
 * odmítání každého předání.
 */
final class GatewayConfig
{
    /** @throws InvalidArgumentException adresa gateway bez tajemství */
    public static function stream(): ConversationStream
    {
        $url = config('services.gateway.url');
        $secret = config('services.gateway.secret');

        if (! is_string($url) || $url === '') {
            return new StreamOff;
        }
        if (! is_string($secret) || $secret === '') {
            throw new InvalidArgumentException('GATEWAY_URL je nastavená bez GATEWAY_RELAY_SECRET: gateway by každé předání streamu odmítla.');
        }

        return new GatewayStream($url, $secret);
    }
}
