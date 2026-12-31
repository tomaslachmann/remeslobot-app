<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Appointments;

use App\Domain\Actions\Risk\ActsInternally;

/**
 * Značka typu akce v oblasti termínů ({@see AppointmentsArea}): povolení oblasti termínů platí pro akci jen s ní (#1613).
 * Nese ji podržení termínu (zakladatel 5. 12. 2026: „bara ma podrzet termin a potvrdit sama“), zrušení termínu z pokynu
 * řemeslníka a přesun termínu (zakladatel 8. 12. 2026: „Vše do termínů (Doporučeno)“, #1613 část C, #1601).
 */
interface InAppointmentsArea extends ActsInternally {}
