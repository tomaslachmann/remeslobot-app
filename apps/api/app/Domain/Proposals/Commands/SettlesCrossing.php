<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Rules\Authorization\Crossing;

/**
 * Odložený příkaz, jehož schválením vznikne dohoda, která se může křížit s jinou (#2470; zakladatel 29. 12. 2026: „Jednat,
 * nebo se ptát (Recommended)“): karta pak místo „Schválit“ nabídne „Jednej sama“ a „Ptej se dál“. Schválení se podle příkazu
 * nevětví, zeptá se modulu; volbu nese odpověď řemeslníka (`{"decision": "approve", "crossing": "act", "crosses": "…"}`)
 * a příkaz ji čte z {@see ApprovedCommand::$answer}.
 */
interface SettlesCrossing extends DeferredCommand
{
    /** Pole odpovědi s volbou: {@see self::ACT}, nebo {@see self::ASK}. */
    public const string ANSWER = 'crossing';

    /** V místě střetu má Bára jednat sama: přednost dostane ta z obou dohod, která povoluje. */
    public const string ACT = 'act';

    /** V místě střetu se má Bára ptát dál: dohoda se zapíše bez přednosti. */
    public const string ASK = 'ask';

    /** Pole odpovědi s ID verze dohody, kterou karta jmenovala: volba platí jen o tomhle střetu. */
    public const string WITH = 'crosses';

    /**
     * Střet, který by schválením teď vznikl; `null`, když žádný.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function crossing(array $input): ?Crossing;
}
