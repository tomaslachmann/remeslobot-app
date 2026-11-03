<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\ConversationServiceProvider;
use App\Domain\Conversation\EntryAuthor;
use App\Support\Registry\Named;

/**
 * Druh záznamu rozhovoru (text řemeslníka, text parťáka, blok, odkaz na návrh nebo krok…):
 * modul v podsložce `Kinds/<Druh>` registrovaný pod {@see ConversationServiceProvider::KINDS}.
 * Jádro rozhovoru se podle druhu nevětví: kdo záznam píše, jaký má obsah a co z něj uvidí
 * aplikace, říká modul. Nový druh (souhrn dne #220, diktát) = nový modul a registrace.
 */
interface EntryKind extends Named
{
    /** Kdo záznam tohoto druhu píše. */
    public function author(): EntryAuthor;

    /**
     * Ověří obsah a odkazy záznamu; pole či odkazy navíc jsou chyba. Že odkazovaný návrh nebo
     * krok ve firmě existuje, ověří jádro.
     *
     * @throws Rejection
     */
    public function validate(EntryContent $content): void;

    /** Co z obsahu záznamu ukáže aplikace. */
    public function view(ConversationEntry $entry): EntryView;
}
