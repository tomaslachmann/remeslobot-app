<?php

namespace App\Domain\Proposals\Commands\AdoptRuleTemplates;

use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rules\Templates\RuleTemplates;

/**
 * Pobídka pro Báru po zapsání oboru firmy (#305): věta ve větě souhlasu s kartou oboru ({@see ReportsOutcome}),
 * že firma má nepřijaté výchozí dohody oboru a že je má nabídnout. Obor firmy (volný text) kód nečte (ADR 0041), takže
 * věta vyjmenuje klíče oborů, které ještě šablonu k potvrzení mají ({@see RuleTemplates::tradesToOffer()}), a výběr nechá
 * na modelu. Nabídka se řídí výsledkem, ne jen pokynem v instrukcích: v tahu, kdy Bára obor navrhuje, ještě zapsaný
 * není. Jednou: firma, která nabídku kartou odmítla, ji po dalším zápisu oboru znovu nedostane.
 */
final readonly class RuleTemplatesOffer
{
    /** TODO(#746): změna textu pro model bez evalu. */
    private const string NOTE = 'Výchozí dohody, které firma ještě nemá, mám pro obory: %s. Když obor firmy mezi nimi je, nabídni je jednou přes propose_rule_templates; když ne, nic nenavrhuj.';

    public function __construct(private RuleTemplates $templates) {}

    /** Věta pro model, nebo `null`: obor firmy je smazaný, není co nabídnout, nebo firma nabídku už odmítla. */
    public function note(): ?string
    {
        if (Company::current()->trade === null || $this->declined()) {
            return null;
        }
        $trades = $this->templates->tradesToOffer();

        return $trades === [] ? null : sprintf(self::NOTE, implode(', ', $trades));
    }

    private function declined(): bool
    {
        return Proposal::query()->where('type', ApprovalType::NAME)->where('payload->command->type', AdoptRuleTemplatesCommand::NAME)
            ->where('outcome', SettlementOutcome::Declined->value)->exists();
    }
}
