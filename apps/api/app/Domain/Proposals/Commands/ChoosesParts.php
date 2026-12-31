<?php

namespace App\Domain\Proposals\Commands;

/**
 * Odložený příkaz, ze kterého řemeslník může schválit jen některé části (#2538). Karta nabídne souhlas se všemi
 * (`{"decision": "approve", "parts": [0, 2]}`), po „Upravit“ pošle jen vybrané; příkaz je čte
 * z {@see ApprovedCommand::$answer}. Schválení se podle příkazu nevětví, zeptá se modulu.
 */
interface ChoosesParts extends DeferredCommand
{
    /** Pole odpovědi s pořadím vybraných částí. */
    public const string ANSWER = 'parts';

    /**
     * Pořadí částí, ze kterých se vybírá.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @return list<int>
     */
    public function choosable(array $input): array;
}
