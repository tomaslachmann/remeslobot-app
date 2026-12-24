<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, která je částí širší oblasti (připomínání nabídek je o penězích, #56): zprávu v ní drží i zákaz širší oblasti
 * a vlastní text s jejím tématem i „zeptej se“ v širší oblasti ({@see MessageAreas::covering()}). Oblast bez téhle
 * schopnosti stojí sama.
 */
interface NarrowsArea
{
    /** Jméno širší oblasti. */
    public function within(): string;
}
