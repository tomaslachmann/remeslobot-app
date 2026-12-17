<?php

namespace App\Domain\Assistant\Tools\EndRule;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\EndRule\EndRuleCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Book\RuleBookEntry;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;

/**
 * Ukončení dohody bez náhrady `end_rule(rule_version_id)` (#1616, zakladatel 25. 11. 2026: dohoda se ruší „Přes Báru
 * (Doporučeno)“, žádný vypínač ani formulář; karta „Vždy s potvrzením“). Řemeslník řekne „urgovat už nemusíš“, Bára
 * vybere dohodu a z volání vznikne karta s odloženým příkazem {@see EndRuleCommand}, který po souhlasu ukončí dohodu
 * ({@see EndRule}) za řemeslníka. Nic se nemaže. Karta, a s ní výsledek pro Báru, řekne i to, co bude platit potom.
 * Chce-li řemeslník místo dohody jinou („u Nováka se mě zase ptej“), je to nová dohoda (`propose_rule` se `supersedes`):
 * ukončení by pustilo obecnější dohodu.
 *
 * Kterou dohodu řemeslník myslí, posoudí model (ADR 0041): bez `rule_version_id` dostane platné dohody firmy s ID,
 * větou, pro koho platí, původem (výchozí je `default`) a jestli ji vynucuje kód (stejné řádky jako Šuplík,
 * {@see RuleBook}), a když to z řemeslníkových slov není jasné, zeptá se ho. Jen v režimu řemeslník: zákazník operaci
 * nemá a Hlídač s nikým nemluví. Druhou kartu téže dohody, dokud první čeká, nezaloží. Třída nástroje je zápis bez dopadu ven (`RaiseProposal`): zakládá jen kartu.
 */
final readonly class EndRuleTool implements TurnTool
{
    public const string NAME = 'end_rule';

    public const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** Bez ID výpis platných dohod a co s ním. TODO(#746): změna textu pro model bez evalu. */
    public const string CHOOSE = 'Nic se zatím nenavrhlo. Výše jsou dohody, které teď platí. Vyber tu, kterou řemeslník myslí, '
        .'a zavolej end_rule znovu s jejím id. Když z jeho slov není jasné, kterou myslí, zeptej se ho.';

    /** Žádná dohoda neplatí. TODO(#746): změna textu pro model bez evalu. */
    public const string NONE = 'Nic se nenavrhlo: žádná dohoda teď neplatí, není co ukončit. Řekni mu to.';

    private const string FAILED = 'Návrh nešel založit';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Když řemeslník řekne, že nějaká dohoda už neplatí a máš se jí přestat řídit („urgovat už nemusíš“), '
        .'navrhni mu její ukončení. Bez rule_version_id dostaneš dohody, které teď platí. Skončí až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE.' '
        .'Když chce dohodu jen změnit (třeba „u Nováka se mě zase ptej“), je to nová dohoda, která ji nahradí (propose_rule se supersedes), ne ukončení: '
        .'po ukončení by platila obecnější dohoda.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"rule_version_id":{"type":"string","maxLength":120,"description":"id dohody z výpisu end_rule. Vynech, když výpis ještě nemáš."}'
        .'}}';

    public function __construct(private CommandCards $cards, private EndRuleCommand $command, private RuleBook $rules) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /**
     * Výpis platných dohod, karta ukončení, nebo proč nevznikla. Obnovený tah návrh znovu neskládá: karta založená
     * týmž klíčem čeká, i když ji řemeslník mezitím vyřídil.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $id = trim(is_string($call->input['rule_version_id'] ?? null) ? $call->input['rule_version_id'] : '');
        if ($id === '') {
            return CompanyContext::run($run->turn->companyId, fn (): ToolOutcome => $this->inForce());
        }

        return $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->card($id, $run), self::FAILED, replacing: ['rule_version_id'], cardInResult: true);
    }

    /** Platné dohody firmy s ID pro Báru; ve firmě z kontextu. */
    private function inForce(): ToolOutcome
    {
        $entries = $this->rules->entries();
        if ($entries === []) {
            return new ToolOutcome(self::NONE);
        }
        $timezone = Company::current()->timezone;
        $rows = array_map(fn (RuleBookEntry $entry) => [
            'id' => $entry->rule->versionId,
            'sentence' => $entry->rule->sentence,
            'applies_to' => $entry->scopeLabel,
            'origin' => $entry->rule->origin?->value,
            'enforced' => $entry->enforced,
            'valid_from' => $entry->rule->validFrom === null ? null : IsoTimeRange::instantIn($entry->rule->validFrom, $timezone),
        ], $entries);

        return new ToolOutcome(SourcedResult::of(self::NAME, ['in_force' => $rows])->text."\n\n".self::CHOOSE);
    }

    /** Karta z ověřeného vstupu, ve firmě tahu; text karty je příkazu. */
    private function card(string $id, ToolRun $run): Deferral|ToolOutcome
    {
        $input = ['rule_version_id' => strtolower($id)];
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        try {
            $this->command->validate($input, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage().' Platné dohody dostaneš z end_rule bez rule_version_id.');
        }

        return new Deferral($subject, (string) $this->command->text($input), new CommandCall(EndRuleCommand::NAME, $input));
    }
}
