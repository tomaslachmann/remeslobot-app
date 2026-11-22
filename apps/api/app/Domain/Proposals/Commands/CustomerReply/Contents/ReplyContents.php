<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents;

use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr obsahů odpovědi na kartě `customer_reply` (pod {@see ProposalsServiceProvider::REPLY_CONTENTS}, #227).
 *
 * @extends NamedRegistry<ReplyContent>
 */
final class ReplyContents extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Obsah odpovědi zákazníkovi';
    }

    protected function type(): string
    {
        return ReplyContent::class;
    }
}
