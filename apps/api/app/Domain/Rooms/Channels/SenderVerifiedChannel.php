<?php

namespace App\Domain\Rooms\Channels;

/**
 * Kanál, u kterého identifikátor odesílatele od poskytovatele bereme jako ověřený (#1996): zpráva z něj dělá člověka,
 * kterému identifikátor patří, známým zákazníkem a jeho kontakt i oprava jména platí hned. Dnes SMS. Kanál to o sobě
 * říká tím, že rozhraní implementuje; výchozí je neověřený odesílatel a jádro se podle jména kanálu nevětví.
 *
 * TODO(#242): e-mail (příjem, rozdělený z #38) až s ověřením odesílatele (SPF, DKIM, DMARC z verdiktu SES); hlavička `From:` se dá podvrhnout.
 * TODO(#45): hovor neověřuje nikdy, číslo volajícího se podvrhne snadno.
 */
interface SenderVerifiedChannel extends Channel {}
