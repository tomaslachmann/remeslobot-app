<?php

namespace App\Domain\Assistant\WaitingStep;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;

/**
 * Fakt o čekajícím kroku ve výsledku nástroje pro model (rozhodnutí zakladatele 9. 12. a 20. 12. 2026: Bára nemluví
 * o mechanice karet, řešit to jednou). Výsledek, který mluví o čekající kartě ({@see ToolOutcome::waitingCard()}), dostane
 * od jádra tahu (`ToolCalls`) jednu větu z dat karty: na co čeká a jak řemeslník odpoví, a id pro nástroje. Slovník
 * mechaniky (karta, tlačítko, schválit) v ní není; nástroje větu neskládají a model ji neodvozuje z popisu nástroje.
 *
 * Jestli souhlas chce podpis v telefonu, říká karta sama (`requires_signature`), ne druh nástroje (#1810: IČO a plátcovství
 * podpis chtějí, ostatní údaje firmy ne); jestli ho telefon už nabízí, říká žádost o podpis u karty (review #2153 L1). TODO(#1785): na telefonu bez podpisu zařízení (Android) Face ID ani kód
 * nenabídne, věta s podpisem tam neplatí. TODO(#746): nový text pro model bez evalu.
 */
final readonly class WaitingStepNote
{
    /** Konec věty v každém režimu stejně: druhá otázka na totéž nevzniká (#56). Znovu poslat úkon s opravou smí, někdy to výsledek nástroje sám radí. */
    private const string ONCE = 'Na totéž se ho zvlášť neptej.';

    /** Karta bez podpisu: schválí ji i jeho věta v rozhovoru (rozhodnutí zakladatele 6. 12. 2026). Podmět výslovně (review #2153 S1). */
    public const string BY_WORD = 'Čeká to na ano řemeslníka; stačí, když ho řekne v rozhovoru. '.self::ONCE;

    /** Karta s podpisem, ke které už je žádost o podpis: telefon mu Face ID nebo kód nabídne sám (#1810). */
    public const string IN_PHONE = 'Čeká to na ano řemeslníka v telefonu (Face ID nebo kód), telefon mu ho nabídne sám. '.self::ONCE;

    /**
     * Karta s podpisem bez žádosti o podpis (třeba z Hlídače, review #2153 L1): telefon sám nic nenabídne, dokud ano neřekne;
     * pak ho potvrdí v telefonu.
     */
    public const string IN_PHONE_AFTER_YES = 'Čeká to na ano řemeslníka; až ho řekne, potvrdí ho ještě v telefonu (Face ID nebo kód). '.self::ONCE;

    /**
     * Výsledek `$outcome` firmy `$companyId` s větou o čekajícím kroku a jeho id ({@see ToolOutcome::CARD_ID}); výsledek bez
     * čekající karty beze změny. Volá ho jádro tahu u každého výsledku jednou, před zápisem do paměti nástrojů.
     */
    public function noted(ToolOutcome $outcome, string $companyId): ToolOutcome
    {
        $cardId = $outcome->cards->waitingId;
        if ($cardId === null) {
            return $outcome;
        }
        $card = CompanyContext::run($companyId, fn (): ?Proposal => Proposal::query()->find($cardId));

        return $outcome->saying($outcome->text.' '.self::sentence($card).' '.sprintf(ToolOutcome::CARD_ID, $cardId));
    }

    /**
     * Věta o tom, na co krok `$card` čeká: telefon podpis nabízí, jen když k ní žádost o podpis vznikla
     * ({@see Proposal::signatureRequest()}); bez žádosti ho potvrdí po svém ano, bez podpisu stačí jeho věta.
     */
    public static function sentence(?Proposal $card): string
    {
        if ($card === null || ! $card->requires_signature) {
            return self::BY_WORD;
        }

        return $card->signatureRequest() === null ? self::IN_PHONE_AFTER_YES : self::IN_PHONE;
    }
}
