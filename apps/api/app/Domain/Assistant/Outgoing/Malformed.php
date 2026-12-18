<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\TurnFinish;

/**
 * Návrh porušil formální kontrakt cesty (prázdný text, zástupná místa, tvrzení bez opory, rada k tvrzení): ke kontrole
 * nejde a počítá se jako formální neúspěch ({@see AttemptFailure::Formal}).
 */
final readonly class Malformed
{
    /**
     * @param  string  $retry  co Bára dostane, když má další pokus
     * @param  string|null  $reason  co Bára dostane za větou o vyčerpaných pokusech; `null` = jen ta věta
     * @param  bool  $namedOnly  vrací `$retry` jen tvrzení, která jmenuje (nález kontroly nad textem na konci tahu),
     *                           ne celý text? Pak k výtce jádro přidá, co zůstává ({@see TurnFinish::$namedOnly})
     */
    public function __construct(public string $retry, public ?string $reason = null, public bool $namedOnly = false) {}
}
