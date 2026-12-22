<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesAutonomy;
use App\Domain\Rooms\Outbound\TemplateAreas\SignsAutonomy;

/**
 * Oblast peněz: šablona, která zákazníkovi slibuje nebo potvrzuje něco o penězích. Žádná taková šablona zatím není;
 * oblast už ale jde jmenovat v dohodě „nikdy nezahajuj“ (#260: oblast `appointments`, `money`, `messages`). Na potvrzení,
 * dokud řemeslník oblast nepovolí, jako ostatní oblasti; povolení peněz ale platí jen podepsané ({@see SignsAutonomy}, #1617).
 */
final readonly class MoneyArea implements ConfirmUntilGranted, DescribesAutonomy, SignsAutonomy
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

    /** Dohoda o samostatnosti pustí jen vystavení faktury ({@see InMoneyArea}): karta řekne přesně, co se povolí (#1617). TODO(#746): text bez evalu. */
    public function autonomyAbout(): string
    {
        return 'o vystavení faktur a jejich odeslání zákazníkovi';
    }

    /**
     * Jen vystavení faktury ({@see InMoneyArea}, #1613: „vystavení dokladu → peníze“). Ruční platba jde vždy kartou
     * (zakladatel 8. 12. 2026: „Vždy kartou (Doporučeno)“), ceník a mazání taky (25. 11. 2026: „Vždy kartou s Face ID
     * (Doporučeno)“), dobropis a sleva se potvrzují vždy: značku nenesou.
     */
    public function markers(): array
    {
        return [InMoneyArea::class];
    }
}
