<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\Tools\AttemptFailure;

/**
 * Návrh porušil formální kontrakt cesty (prázdný text, zástupná místa, tvrzení bez opory, rada k tvrzení): ke kontrole
 * nejde a počítá se jako formální neúspěch ({@see AttemptFailure::Formal}).
 */
final readonly class Malformed
{
    /**
     * @param  string  $retry  co Bára dostane, když má další pokus
     * @param  string|null  $reason  co Bára dostane za větou o vyčerpaných pokusech; `null` = jen ta věta
     */
    public function __construct(public string $retry, public ?string $reason = null) {}
}
