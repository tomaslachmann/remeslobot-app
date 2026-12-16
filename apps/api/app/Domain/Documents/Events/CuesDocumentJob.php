<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\Cueing;
use App\Domain\Jobs\Events\CuesLinkedJob;

/**
 * Nad vystavením dokladu a nad platbou k němu se parťák zamyslí u zakázky dokladu (#1518, ADR 0044) podle společné
 * vazby {@see CuesLinkedJob}. Doklad bez zakázky (jen člověk, {@see DocumentOwner}) podnět nemá. Třída s touto
 * vlastností implementuje {@see Cueing}; platí pro každý typ dokladu, dobropis nese zakázku opravované faktury.
 */
trait CuesDocumentJob
{
    use CuesLinkedJob;
}
