<?php

namespace App\Domain\Assistant\Tools\WaitingStep;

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
 * podpis chtějí, ostatní údaje firmy ne). TODO(#1785): na telefonu bez podpisu zařízení (Android) Face ID ani kód
 * nenabídne, věta s podpisem tam neplatí. TODO(#746): nový text pro model bez evalu.
 */
final readonly class WaitingStepNote
{
    /** Karta bez podpisu: schválí ji i jeho věta v rozhovoru (rozhodnutí zakladatele 6. 12. 2026). */
    public const string BY_WORD = 'Čeká to na jeho ano; stačí, když ho řekne v rozhovoru.';

    /** Karta s podpisem: věta souhlasu vyžádá podpis a telefon mu Face ID nebo kód nabídne sám (#1810). */
    public const string IN_PHONE = 'Čeká to na jeho ano v telefonu (Face ID nebo kód), telefon mu ho nabídne sám.';

    /**
     * Výsledek `$outcome` firmy `$companyId` s větou o čekajícím kroku a jeho id ({@see ToolOutcome::CARD_ID}); výsledek bez
     * čekající karty beze změny. Volá ho jádro tahu u každého výsledku jednou, před zápisem do paměti nástrojů.
     */
    public function noted(ToolOutcome $outcome, string $companyId): ToolOutcome
    {
        $cardId = $outcome->waitingCardId;
        if ($cardId === null) {
            return $outcome;
        }
        $signed = CompanyContext::run($companyId, fn (): bool => (bool) Proposal::query()->whereKey($cardId)->value('requires_signature'));

        return $outcome->saying($outcome->text.' '.self::sentence($signed).' '.sprintf(ToolOutcome::CARD_ID, $cardId));
    }

    /** Věta o tom, na co krok čeká: s podpisem v telefonu, nebo stačí jeho věta. */
    public static function sentence(bool $signed): string
    {
        return $signed ? self::IN_PHONE : self::BY_WORD;
    }
}
