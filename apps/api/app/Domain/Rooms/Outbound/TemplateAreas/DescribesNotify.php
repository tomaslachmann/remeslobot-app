<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, o které dohoda o komunikaci (#2537) mluví jinak, než jak se jmenují její zprávy ({@see TemplateArea::about()}):
 * věta dohody a její popis pro model ji pak jmenují tímhle ({@see MessageAreas::notifyAbout()}). Třeba oblast zpráv:
 * „o ostatním“ dává smysl jen vedle slova „zprávy“, věta „O ostatním mi nedávej vědět.“ ne (review #2562 B1).
 */
interface DescribesNotify
{
    /** O čem je dohoda o komunikaci v oblasti, jako začátek věty „… mi nedávej vědět.“ malým písmenem. */
    public function notifyAbout(): string;
}
