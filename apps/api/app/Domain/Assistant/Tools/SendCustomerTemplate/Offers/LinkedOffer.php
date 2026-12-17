<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;

/**
 * Nabídka šablony s odkazem ({@see MessageTemplate::link()}, #56): kromě tvrzení najde i odkaz, který zpráva ponese.
 * Šablona bez odkazu tuhle schopnost nemá; jádro nástroje se podle šablony nevětví, jen se zeptá, jestli ji nabídka má.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
interface LinkedOffer extends TemplateOffer
{
    /**
     * Odkaz zprávy ze záznamů `$ids` pro zákazníka místnosti z ohniska `$focus`, nebo proč ho poslat nejde (text pro
     * model). Odkaz musí být ten, který zákazník už dostal: myšlení nový nevydává. Čte ve firmě volajícího.
     *
     * @param  array<string, string>  $ids
     * @param  Focus  $focus
     */
    public function link(array $ids, array $focus): MessageLinkRef|string;
}
