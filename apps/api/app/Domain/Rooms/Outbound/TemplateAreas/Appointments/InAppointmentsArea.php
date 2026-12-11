<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Appointments;

/**
 * Značka typu akce v oblasti termínů ({@see AppointmentsArea}): povolení oblasti termínů platí pro akci jen s ní (#1613).
 * Nese ji podržení termínu (zakladatel 5. 12. 2026: „bara ma podrzet termin a potvrdit sama“) a zrušení termínu z pokynu
 * řemeslníka (zakladatel 8. 12. 2026: „Vše do termínů (Doporučeno)“, #1613 část C).
 */
interface InAppointmentsArea {}
