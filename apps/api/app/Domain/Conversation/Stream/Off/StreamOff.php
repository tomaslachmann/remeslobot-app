<?php

namespace App\Domain\Conversation\Stream\Off;

use App\Domain\Conversation\Stream\ConversationStream;

/**
 * Stream bez gateway (nenastavená `GATEWAY_URL`: vývoj, testy, server bez gateway): zprávu
 * nikomu nepředá a aplikace dočte rozhovor po kurzoru `seq`.
 */
final readonly class StreamOff implements ConversationStream
{
    public function publish(string $companyId, string $userId, array $message): bool
    {
        return false;
    }
}
