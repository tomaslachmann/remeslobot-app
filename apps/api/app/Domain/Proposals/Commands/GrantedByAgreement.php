<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Action;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Types\Answer;

/**
 * Odložený příkaz, jehož kartu smí místo řemeslníka schválit dohoda o samostatnosti (#1613 část C; zakladatel
 * 8. 12. 2026: „Kartu schválí dohoda (Doporučeno)“). Příkaz sám řekne, které akce po souhlasu provede: o nich
 * rozhoduje brána dohod (typ akce a zákazník z {@see ConcernsCustomer}), nikdy volající ({@see AnswerCardByAgreement}).
 * Karta, jejíž příkaz se takhle nehlásí, nebo nevrátí žádnou akci, dohodou neprojde (fail-closed). Dohoda dává jen
 * souhlas: odpověď karty, která je závazná ({@see Answer::$binding}); jiná možnost, která by k příkazu vedla taky
 * (třeba „jiný čas“), se dohodou nezapíše. Akce, která zákazníka nedeklaruje ({@see ConcernsCustomer}) ani není
 * výslovně bez něj (`ConcernsNoCustomer`), povolení nedostane.
 */
interface GrantedByAgreement extends DeferredCommand
{
    /**
     * Akce, které příkaz z ověřeného vstupu po souhlasu provede; dohoda musí povolit každou.
     *
     * @param  array<string, mixed>  $input
     * @return list<Action>
     */
    public function grantedActions(array $input): array;
}
