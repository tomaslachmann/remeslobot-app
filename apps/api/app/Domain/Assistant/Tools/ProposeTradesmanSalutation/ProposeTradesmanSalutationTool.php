<?php

namespace App\Domain\Assistant\Tools\ProposeTradesmanSalutation;

use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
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
use App\Domain\Proposals\Commands\SetTradesmanSalutation\SetTradesmanSalutationCommand;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Návrh oslovení v rozhovoru `propose_tradesman_salutation` (#1651, UC-3): řemeslník řekne „říkej mi Pepo“ a Bára to navrhne
 * kartou. Oslovení pošle model tak, jak ho řemeslník řekl; kód nic neskloňuje (ADR 0041). Patří členovi, který rozhovor vede,
 * jiného člena karta nezmění. Zapíše se až po souhlasu ({@see SetTradesmanSalutationCommand}). Jen v režimu řemeslník;
 * texty zákazníkům řeší `propose_account_name_forms`.
 */
final readonly class ProposeTradesmanSalutationTool implements TurnTool
{
    public const string NAME = 'propose_tradesman_salutation';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne, jak řemeslníka oslovuješ v rozhovoru s ním, když to řekl („říkej mi Pepo“, „oslovuj mě Petře“). '
        .'salutation je oslovení tak, jak ho řekl, v 1. pádě (Pepa, Petr), neskloňuj ho. Měníš tím jen to, jak oslovuješ jeho; co o něm píšeš zákazníkům, se nemění. '
        .'Když chce, abys ho zase oslovovala jménem z účtu, pošli salutation prázdné. Když z jeho slov není jasné, jak chce oslovovat, zeptej se. Změní se až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE;

    public function __construct(private CommandCards $cards, private SetTradesmanSalutationCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'salutation' => ['type' => 'string', 'description' => 'Oslovení v 1. pádě, jak ho řemeslník řekl (Pepa, Petr); prázdné, když chce zpátky jméno účtu.'],
        ]), StrictSchema::JSON_FLAGS));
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

    /** Karta s oslovením, nebo proč nevznikla (prázdné nebo neplatné). Stejnou čekající kartu nová nezdvojí, jinou nahradí ({@see CommandCards}). */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($call, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                $input = SetTradesmanSalutationCommand::input(is_string($call->input['salutation'] ?? null) ? $call->input['salutation'] : '');
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetTradesmanSalutationCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
