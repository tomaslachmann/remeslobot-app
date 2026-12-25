<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, která je částí širší oblasti (připomínání nabídek je o penězích, #56): rozhoduje o ní i dohoda o širší
 * oblasti, zákaz i samostatnost, na témž rozsahu ta novější ({@see MessageAreas::covering()}). Oblast bez téhle
 * schopnosti stojí sama.
 */
interface NarrowsArea
{
    /** Jméno širší oblasti. */
    public function within(): string;
}
