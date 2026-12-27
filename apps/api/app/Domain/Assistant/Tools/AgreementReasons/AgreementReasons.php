<?php

namespace App\Domain\Assistant\Tools\AgreementReasons;

use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Dohody, které se s úkonem potkaly ({@see Decision::$reasons}), větou pro model (ADR 0051, scénář 12: odmítnutí jmenuje
 * všechny dohody, které rozhodly): kanonická věta každé dohody a pro koho platí. Bára je řemeslníkovi řekne svými slovy.
 * Čte ve firmě z `CompanyContext::run()` volajícího (popisek rozsahu je jméno z databáze).
 *
 * TODO(#746): texty pro model bez evalu.
 */
final readonly class AgreementReasons
{
    /** Za větu odmítnutí; `%s` je výčet dohod ({@see self::ITEM}). */
    public const string MET = ' O téhle zprávě mluví tyhle dohody: %s.';

    /** Jedna dohoda výčtu: věta a pro koho platí. */
    public const string ITEM = '„%s“ (platí pro: %s)';

    /** Dohoda, kterou přebila konkrétnější ({@see Reason::$overruled}). */
    public const string OVERRULED = '„%s“ (platí pro: %s; přebila ji konkrétnější dohoda)';

    public function __construct(private ScopeTypes $scopes) {}

    /**
     * Věta se všemi dohodami, které mluví o provedení, kromě `$named`, kterou už řekla věta odmítnutí; prázdná, když
     * žádná další není. Dohoda o komunikaci ({@see Reason::$says} `null`) o tom, jestli zpráva smí odejít, nemluví.
     */
    public function met(Decision $decision, ?Reason $named = null): string
    {
        $others = array_filter($decision->reasons, fn (Reason $reason): bool => $reason !== $named && $reason->says !== null);

        return $others === [] ? '' : sprintf(self::MET, implode(', ', array_map($this->item(...), $others)));
    }

    /** Pro koho dohoda `$reason` platí: „celá firma“, jméno člověka, zakázka. */
    public function scope(Reason $reason): string
    {
        return (string) $reason->rule->scopeLabel($this->scopes);
    }

    private function item(Reason $reason): string
    {
        return sprintf($reason->overruled ? self::OVERRULED : self::ITEM, $reason->rule->sentence, $this->scope($reason));
    }
}
