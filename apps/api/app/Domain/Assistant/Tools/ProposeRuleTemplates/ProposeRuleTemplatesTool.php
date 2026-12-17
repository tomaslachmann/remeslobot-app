<?php

namespace App\Domain\Assistant\Tools\ProposeRuleTemplates;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\AdoptRuleTemplates\AdoptRuleTemplatesCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Templates\RuleTemplates;

/**
 * Výchozí dohody oboru při seznámení `propose_rule_templates` (#305): Bára podle oboru firmy (volný text v kontextu)
 * vybere klíč šablony a navrhne kartou celou šablonu oboru ({@see AdoptRuleTemplatesCommand}); jedno „ano“ ji potvrdí
 * celou (zakladatel 21. 11. 2026, #262). Obor firmy kód nečte ani nepřekládá (ADR 0041); klíč bez šablony vrátí
 * modelu obory, které šablonu mají ({@see RuleTemplates::trades()}). Výčet ve schématu být nemůže: definici nástroje
 * staví i kontrola režimů při startu aplikace, kdy databáze nemusí být migrovaná. Třída nástroje je zápis bez dopadu ven (`RaiseProposal`), zakládá jen kartu;
 * stejná čekající karta druhou nezaloží. Jen v režimu řemeslník; zákazník ani Hlídač dohody nepotvrzují.
 */
final readonly class ProposeRuleTemplatesTool implements TurnTool
{
    public const string NAME = 'propose_rule_templates';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Stejná čekající karta pro tentýž obor druhou nezaloží. */
    private const array REPLACING = ['trade'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi výchozí dohody jeho oboru, aby nezačínal prázdný (třeba kdy urgovat nabídku nebo připomenout fakturu). '
        .'Obor pošli jako anglický klíč podle toho, co firma dělá (je v kontextu), třeba pro podlaháře flooring; když pro něj dohody nemám, vrátím ti obory, pro které je mám. '
        .'Potvrdí je jedním souhlasem na kartě všechny; jednotlivou dohodu pak může vypnout nebo upravit.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string KNOWN_TRADES = 'Výchozí dohody mám pro obory: %s. Když mezi nimi obor firmy není, nic nenavrhuj.';

    public function __construct(private CommandCards $cards, private AdoptRuleTemplatesCommand $command, private RuleTemplates $templates) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'trade' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Klíč oboru šablony anglicky, jedním slovem malými písmeny.'],
            ],
            'required' => ['trade'],
            'additionalProperties' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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

    /** Karta s větami šablon, nebo proč nevznikla (neznámý obor, firma šablonu už má celou). */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($call, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $input = AdoptRuleTemplatesCommand::input(is_string($call->input['trade'] ?? null) ? $call->input['trade'] : '');
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                $known = $rejection->reasonCode === 'rule_template_not_found' ? ' '.sprintf(self::KNOWN_TRADES, implode(', ', $this->templates->trades())) : '';

                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage().$known);
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(AdoptRuleTemplatesCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
