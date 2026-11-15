<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;

/**
 * Druh tvrzení strany řemeslníka: opírá se o to, co řemeslník řekl Báře v rozhovoru (návrh §2.2, #181). Patří jen
 * zprávě na pokyn řemeslníka ({@see DraftCustomerMessageTool}, varianta `reply_customer` pro režim `tradesman`, #631);
 * odpověď zákazníkovi ({@see ReplyCustomerTool}) ho nenabízí ani nepřijme. Druh bez téhle značky patří straně
 * zákazníka. Strany drží registr ({@see ClaimKinds::side()}), nástroje se podle druhu nevětví.
 */
interface ForTradesman {}
