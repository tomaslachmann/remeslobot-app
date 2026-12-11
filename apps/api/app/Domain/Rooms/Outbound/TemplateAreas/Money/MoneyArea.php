<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;

/**
 * Oblast peněz: šablona, která zákazníkovi slibuje nebo potvrzuje něco o penězích. Žádná taková šablona zatím není;
 * oblast už ale jde jmenovat v dohodě „nikdy nezahajuj“ (#260: oblast `appointments`, `money`, `messages`). Na potvrzení,
 * dokud řemeslník oblast nepovolí, jako ostatní oblasti; nová firma ji má povolenou výchozí dohodou (#1930).
 */
final readonly class MoneyArea implements ConfirmUntilGranted, TemplateArea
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
     * Do oblasti peněz patří jen tvrzení o vystavené faktuře v odpovědi zákazníkovi ({@see InMoneyArea}, #1930). Žádná
     * akce sem zatím nepatří (#1613): ruční platba jde vždy kartou (zakladatel 8. 12. 2026: „Vždy kartou (Doporučeno)“)
     * a vystavení dokladu má podpis zařízení, který povolení z nepodepsané dohody nenahradí.
     * TODO(#58): s podepsanou dohodou samostatnosti zařadit vystavení dokladu sem (ticket #1613: „vystavení dokladu → peníze“).
     */
    public function markers(): array
    {
        return [InMoneyArea::class];
    }
}
