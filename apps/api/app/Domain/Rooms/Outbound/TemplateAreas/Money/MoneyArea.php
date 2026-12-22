<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\SignsAutonomy;

/**
 * Oblast peněz: šablona, která zákazníkovi slibuje nebo potvrzuje něco o penězích. Žádná taková šablona zatím není;
 * oblast už ale jde jmenovat v dohodě „nikdy nezahajuj“ (#260: oblast `appointments`, `money`, `messages`). Na potvrzení,
 * dokud řemeslník oblast nepovolí, jako ostatní oblasti; povolení peněz ale platí jen podepsané ({@see SignsAutonomy}, #1617).
 */
final readonly class MoneyArea implements ConfirmUntilGranted, SignsAutonomy
{
    public const string NAME = 'money';

    public function name(): string
    {
        return self::NAME;
    }

    public function about(): string
    {
        return 'o penězích';
    }

    /**
     * Žádná akce do oblasti peněz zatím nepatří (#1613): ruční platba jde vždy kartou (zakladatel 8. 12. 2026: „Vždy
     * kartou (Doporučeno)“) a vystavení dokladu má podpis zařízení, který povolení z nepodepsané dohody nenahradí.
     * Značka bez úkonu, který povolení může dostat, by v Šuplíku tvrdila, že dohoda o penězích něco povolí.
     * TODO(#58): s podepsanou dohodou samostatnosti zařadit vystavení dokladu sem (ticket #1613: „vystavení dokladu → peníze“).
     */
    public function markers(): array
    {
        return [];
    }
}
