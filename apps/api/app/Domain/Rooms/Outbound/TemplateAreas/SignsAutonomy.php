<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, ve které parťákovi samostatnost povolí jen dohoda podepsaná zařízením řemeslníka ({@see MessageAreas::autonomySigned()},
 * #1617; zakladatel 5. 11. 2026: „Obličej při potvrzení a povolení (Recommended)“). Dnes oblast peněz.
 */
interface SignsAutonomy extends TemplateArea {}
