<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, které nesedí obecný tvar věty dohody o komunikaci zúžené na zprávy, které parťák zahajuje sám („o zprávách
 * o …, které zákazníkům píšeš“; {@see MessageAreas::notifyInitiatedAbout()}, #2537): její zprávy nejdou zákazníkům, nebo
 * by se v ní slova opakovala. Říká celý začátek věty až po sloveso (review #2562 B1).
 */
interface DescribesInitiatedNotify
{
    /** Začátek věty zúžené dohody malým písmenem, až po „píšeš“: „o zprávách s podklady, které účetní píšeš“. */
    public function notifyInitiatedAbout(): string;
}
