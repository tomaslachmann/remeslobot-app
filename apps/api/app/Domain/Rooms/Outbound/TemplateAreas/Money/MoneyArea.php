<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\AsksAboutOwnTexts;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesAutonomy;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rooms\Outbound\TemplateAreas\SignsAutonomy;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\Spoken;

/**
 * Oblast peněz: šablona, která zákazníkovi slibuje nebo potvrzuje něco o penězích. Žádná taková šablona zatím není;
 * oblast už ale jde jmenovat v dohodě „nikdy nezahajuj“ (#260: oblast `appointments`, `money`, `messages`). Na potvrzení,
 * dokud řemeslník oblast nepovolí, jako ostatní oblasti; povolení peněz ale platí jen podepsané ({@see SignsAutonomy}, #1617).
 */
final readonly class MoneyArea implements AsksAboutOwnTexts, ConfirmUntilGranted, DescribesAutonomy, DescribesTopic, SignsAutonomy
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

    /** Dohoda o samostatnosti pustí jen vystavení faktury ({@see InMoneyArea}) a připomenutí nabídky (užší oblast, #56): karta řekne přesně, co se povolí (#1617; zakladatel 25. 12. 2026). TODO(#746): text bez evalu. */
    public function autonomyAbout(): string
    {
        return 'o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek';
    }

    /** „Zeptej se“ v penězích platí i pro zprávu o penězích, kterou Bára píše vlastními slovy (zakladatel 22. 12. 2026). TODO(#746): text bez evalu. */
    public function askingAbout(): string
    {
        return 'o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy';
    }

    /** TODO(#746): text bez evalu. */
    public function topicAbout(): string
    {
        return 'peněz (faktura, záloha, platba, cena)';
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

    public function words(): AreaWords
    {
        return AreaWords::about($this->about(), 'u peněz', new Spoken('peníze vyřizoval{a} {sama}', 'peníze vyřizuju {sama}'));
    }
}
