<?php

namespace App\Domain\Conversation\Kinds\TextUser;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\TextBody;

/**
 * Zpráva řemeslníka parťákovi: `{"text": …}`. Píše ji jen řemeslník sám do svého rozhovoru. Když
 * je odpovědí na otázku parťáka, nese odkaz `proposal_id` na tu otázku (#703); jinak bez odkazů.
 */
final readonly class TextUserKind implements EntryKind
{
    public const string NAME = 'text_user';

    public function name(): string
    {
        return self::NAME;
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Tradesman;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs($content->proposalId === null ? [] : ['proposal']);
        TextBody::validateBody($content);
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return TextBody::view($entry);
    }
}
