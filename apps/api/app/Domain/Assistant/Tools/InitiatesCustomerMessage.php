<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;

/**
 * Nástroj, kterým myšlení zákazníkovi zahajuje zprávu (#227 šablonou, #1281 vlastním textem po kontrole). Všechny
 * takové nástroje sdílí pevné hranice tahu a jádro se podle nástroje nevětví: zákazník dostane za tah nejvýš jednu
 * zprávu nebo kartu se zprávou, ať ji zahájí kterýkoli z nich ({@see TemplateGuards::already()}), nic v režimu „mluvím
 * jen já“ a nic nad tvrdým stropem útraty ({@see TemplateGuards::initiating()}); nad tvrdým stropem se tahu ani
 * nenabízí ({@see ConditionalOffer}). Nový nástroj se zprávou zákazníkovi z myšlení je implementace tohoto rozhraní,
 * pojistky ho pak počítají samy.
 */
interface InitiatesCustomerMessage extends ConditionalOffer {}
