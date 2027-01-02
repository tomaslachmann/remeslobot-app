<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\QuoteFollowUps;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesBan;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesInitiatedNotify;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\NarrowsArea;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\Spoken;

/**
 * Úzká oblast: připomenutí odeslané nabídky, na kterou zákazník nereagoval (šablona `quote_follow_up`, #56). Zakladatel
 * 17. 12. 2026: „Obojí řídí dohoda (Doporučeno)“, u nabídky výchozí „sama a dá vědět“: jestli připomenutí odejde, nebo se
 * Bára nejdřív zeptá, proto říká dohoda, kterou řemeslník vidí a změní, ne kód. Nová firma ji má výchozí; bez dohody
 * vznikne karta jako v každé oblasti.
 *
 * Je uvnitř peněz ({@see NarrowsArea}): co řemeslník řekne o penězích, platí i pro připomenutí nabídky, dokud pro nabídky
 * neřekne něco užšího (zakladatel 25. 12. 2026: „Ano, platí i pro připomenutí (Doporučeno)“).
 */
final readonly class QuoteFollowUpsArea implements ConfirmUntilGranted, DescribesBan, DescribesInitiatedNotify, DescribesTopic, NarrowsArea
{
    public const string NAME = 'quote_follow_ups';

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): text bez evalu. */
    public function about(): string
    {
        return 'o připomínání odeslaných nabídek zákazníkům';
    }

    /** Znění schválil zakladatel 29. 12. 2026 („Nabídky nepřipomínej (Recommended)“). */
    public function banSentence(): string
    {
        return 'Nabídky zákazníkům sama nepřipomínej.';
    }

    public function liftedBanSentence(): string
    {
        return 'Nabídky zákazníkům připomínat můžeš.';
    }

    /** Znění schválil zakladatel 28. 12. 2026 („Schvaluji (Recommended)“, review #2562 B1). */
    public function notifyInitiatedAbout(): string
    {
        return 'o připomínkách nabídek, které zákazníkům píšeš';
    }

    public function within(): string
    {
        return MoneyArea::NAME;
    }

    /** TODO(#746): text bez evalu. */
    public function topicAbout(): string
    {
        return 'připomenutí odeslané nabídky';
    }

    /**
     * Značkou je sama oblast: na rozdíl od ostatních oblastí dohoda pouští přímo šablonu, která do ní patří (brána se na ni
     * ptá třídou oblasti). Další šablona v téhle oblasti by odešla bez ptaní i nové firmě, potřebuje rozhodnutí zakladatele.
     */
    public function markers(): array
    {
        return [self::class];
    }

    public function words(): AreaWords
    {
        return new AreaWords(
            'u připomínek nabídek',
            'u připomínek nabídek',
            'připomínky nabídek',
            new Spoken('nabídky připomínal{a} {sama}', 'nabídky připomínám {sama}'),
            new Spoken('nabídky zákazníkům {sama} nepřipomínal{a}', 'nabídky zákazníkům {sama} nepřipomínám'),
            new Spoken('nabídky zákazníkům mohl{a} připomínat', 'nabídky zákazníkům připomínat můžu'),
        );
    }
}
