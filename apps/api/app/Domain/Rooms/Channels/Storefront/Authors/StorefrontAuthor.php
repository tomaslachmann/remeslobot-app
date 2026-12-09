<?php

namespace App\Domain\Rooms\Channels\Storefront\Authors;

use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\RoomMessage;
use App\Support\Registry\Named;

/**
 * Autor zprávy ve výloze (#1211) jako modul v podsložce `Authors`. Jméno je hodnota {@see AuthorKind}
 * v `room_messages.author_kind`. Výloha se podle autora nevětví, jen se registru ptá na jméno, které
 * zákazník u zprávy uvidí.
 */
interface StorefrontAuthor extends Named
{
    /** @return 'assistant'|'customer'|'tradesman' */
    public function name(): string;

    /** Jméno, kterým zpráva podepíše autora: člen firmy, který ji napsal, nebo persona parťáka. */
    public function displayName(RoomMessage $message): string;
}
