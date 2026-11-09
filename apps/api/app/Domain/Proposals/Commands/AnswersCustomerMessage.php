<?php

namespace App\Domain\Proposals\Commands;

/**
 * Odložený příkaz, který odpovídá na zprávu zákazníka: řemeslník má na kartě vidět, na co souhlasí
 * (#801). Schválení se podle příkazu nevětví, zeptá se modulu.
 */
interface AnswersCustomerMessage extends DeferredCommand
{
    /**
     * Zpráva zákazníka, na kterou příkaz odpovídá; `null` = žádná (zpráva na pokyn řemeslníka).
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function customerInputId(array $input): ?string;
}
