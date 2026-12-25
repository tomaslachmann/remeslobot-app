<?php

namespace App\Domain\Assistant\Tools\Outcome;

use App\Domain\Conversation\Blocks\Block;
use App\Domain\Rooms\Outbound\CheckedReply;

/** Co nástroj připravil k předání. Zápis do rozhovoru nebo odeslání zákazníkovi patří režimu. */
final class ToolHandover
{
    public function __construct(
        public readonly ?Block $block = null,
        public readonly ?string $conversationNote = null,
        public readonly ?CheckedReply $reply = null,
        public readonly ?ToolTemplate $template = null,
        public private(set) ?ReplyDestination $destination = null,
    ) {}

    /** Po rozhodnutí „proveď a oznam“ určuje místnost sám režim. */
    public function withoutDestination(): self
    {
        if ($this->destination === null) {
            return $this;
        }
        $copy = clone $this;
        $copy->destination = null;

        return $copy;
    }
}
