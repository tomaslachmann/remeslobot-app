<?php

namespace App\Domain\Proposals\Commands;

/**
 * Příkaz, jehož provedení vystaví doklad (faktura, dobropis, #1508): řekne, který doklad to je, ať ho aplikace po
 * schválení nabídne otevřít (PDF). Jádro se podle příkazu nevětví, zeptá se modulu.
 */
interface IssuesDocument extends DeferredCommand
{
    /**
     * ID dokladu, který provedení příkazu se vstupem `$input` vystaví; `null`, když ho vstup nenese. Koncept se
     * vystavením mění na místě, takže je to ID konceptu ze vstupu.
     *
     * @param  array<string, mixed>  $input
     */
    public function issuedDocument(array $input): ?string;
}
