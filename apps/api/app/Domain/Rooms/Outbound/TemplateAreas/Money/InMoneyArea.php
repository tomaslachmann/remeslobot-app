<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

/**
 * Značka typu v oblasti peněz ({@see MoneyArea}): povolení oblasti peněz platí pro typ jen s ní (#1613). Nese ji jen
 * tvrzení o vystavené faktuře (`invoice`): zakladatel 11. 12. 2026 (#1930) k částce a splatnosti faktury, kterou
 * zákazník už dostal: „Rovnou sama, jako dohoda (Doporučeno)“.
 */
interface InMoneyArea {}
