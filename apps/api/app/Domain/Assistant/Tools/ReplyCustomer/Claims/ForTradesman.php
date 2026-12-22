<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;

/**
 * Druh tvrzení strany řemeslníka: opírá se o to, co řemeslník řekl Báře v rozhovoru (návrh §2.2, #181). Patří jen
 * zprávě nástrojů termínů na pokyn řemeslníka ({@see OfferAppointmentTool}, {@see CancelAppointmentTool}, přesun termínu);
 * odpověď zákazníkovi ({@see ReplyCustomerTool}) ho nenabízí ani nepřijme. Druh bez téhle značky patří straně
 * zákazníka. Strany drží registr ({@see ClaimKinds::side()}), nástroje se podle druhu nevětví.
 */
interface ForTradesman {}
