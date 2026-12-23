<?php

namespace App\Domain\Conversation\Blocks\HandoverProtocol;

use App\Domain\Conversation\Blocks\BlockType;

/**
 * Předávací protokol, který Bára právě připravila, upravila nebo ukázala (#280): zakázka a `protocol_id`,
 * podle kterého aplikace pod kartou otevře obrazovku s podpisem zákazníka prstem.
 */
final readonly class HandoverProtocolBlock implements BlockType
{
    public const string NAME = 'handover_protocol';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return '{"type":"object","properties":{"protocol_id":{"type":"string"},"job":{"type":"string"}},"required":["protocol_id","job"],"additionalProperties":false}';
    }

    public function brief(array $slots): array
    {
        return array_intersect_key($slots, ['job' => true]);
    }
}
