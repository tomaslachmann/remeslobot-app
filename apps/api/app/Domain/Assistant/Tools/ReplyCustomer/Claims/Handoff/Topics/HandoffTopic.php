<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\Discount\Discount;
use App\Support\Registry\Named;

/**
 * Téma předání (`topic_kind` tvrzení {@see HandoffClaim}, #64): modul v registru {@see HandoffTopics}, jméno je
 * téma rozhodnutí ({@see DecisionTopic}). Tvrzení ani karta se podle tématu nevětví: co zákazník uslyší, jestli
 * smí jít ven i text Báry a jaké volby dostane řemeslník, říká modul.
 */
interface HandoffTopic extends Named
{
    /**
     * Část věty pro zákazníka vedle jiné odpovědi, v první osobě bez rodu a bez slibu: `%s` je zastupovaný člen
     * v pádě, který fráze chce („na slevu se zeptám %s“ s genitivem).
     *
     * @return array{string, NameCase}
     */
    public function phrase(): array;

    /**
     * Zákazník k tématu dostane jen šablonu předání, i když Bára odpovídá ještě něčím jiným: její slova k němu
     * nejdou vůbec, takže nemůže nic slíbit, přiznat ani odmítnout.
     */
    public function withholdsReply(): bool;

    /**
     * Stačí řemeslníkovi otázka, kterou mu tah už položil (#830)? Kód otázku tahu číst neumí (ADR 0041), takže
     * jen u tématu, které se v ní nemusí objevit.
     *
     * @param  Discount|null  $requested  sleva, kterou zákazník chce; `null`, když neřekl kolik
     */
    public function questionSuffices(?Discount $requested): bool;

    /**
     * Pole navíc, která dostane otázka předání pro řemeslníka (třeba volby s částkami). Nabídka už je ověřená
     * oporou tvrzení: patří zákazníkovi a odešla.
     *
     * @param  Discount|null  $requested  sleva, kterou zákazník chce; `null`, když neřekl kolik
     * @return array<string, mixed>
     */
    public function questionFields(?Discount $requested, ?string $quoteId): array;
}
