<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;

/**
 * Nabídka šablony, kterou může něco dočasně podržet, i když její tvrzení platí (#1522: připomínka platby čeká, až
 * řemeslník odpoví na otázku, jestli zákazník zaplatil). Až důvod pomine, jde poslat beze změny. Jádro nástroje se podle
 * šablony nevětví, jen se zeptá, jestli ji nabídka má, jako u {@see LinkedOffer}.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
interface HeldOffer extends TemplateOffer
{
    /**
     * Proč zpráva zákazníkovi z ohniska `$focus` teď neodejde (text pro model), nebo `null`. Čte ve firmě volajícího.
     *
     * @param  Focus  $focus
     */
    public function held(array $focus): ?string;
}
