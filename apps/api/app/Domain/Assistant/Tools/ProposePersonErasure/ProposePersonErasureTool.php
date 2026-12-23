<?php

namespace App\Domain\Assistant\Tools\ProposePersonErasure;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ErasePerson\ErasePersonCommand;
use App\Domain\Proposals\Types\CommandCall;

/**
 * `propose_person_erasure` (#1568): řemeslník řekne „smaž Nováka, chtěl to“ a Bára navrhne výmaz jeho údajů kartou
 * s podpisem ({@see ErasePersonCommand}). Sama nic nesmaže. Jen v režimu řemeslník: žádost zákazníka mu předá
 * `ask_tradesman` a výmaz navrhne až na jeho slovo.
 *
 * Koho smazat, pozná model (ADR 0041); kód ověří, že člověk ve firmě je. Staré ID sloučeného vede na výsledného
 * ({@see PersonTargets::byId()}). Čekající kartu téhož člověka nahradí, když se mezitím změnily jeho zakázky nebo faktury.
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`): zakládá jen kartu. TODO(#746): bez evalu.
 */
final readonly class ProposePersonErasureTool implements TurnTool
{
    public const string NAME = 'propose_person_erasure';

    public const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    public const string FIND_PERSON = self::NOT_PROPOSED.'takového člověka ve firmě nenajdu. Do person_id patří ID nebo adresa záznamu (people/…), '
        .'ne jméno ani telefon. Najdeš je nástrojem '.SearchRecordsTool::NAME.': jméno nebo číslo do query a do kinds people.';

    private const string FAILED = 'Návrh nešel založit';

    private const string DESCRIPTION = 'Navrhne řemeslníkovi nevratné smazání osobních údajů jednoho člověka, třeba když o to zákazník požádal. '
        .'Volej, jen když smazání chce řemeslník. Smaže se až po jeho souhlasu. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Výsledek říká, co se smaže a co zůstane: když jsou v něm otevřené zakázky, práce bez faktury nebo nezaplacené faktury, řekni mu to dřív, než bude souhlasit. '
        .'Když je víc lidí toho jména, zeptej se, kterého myslí.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"person_id":{"type":"string","maxLength":120,"description":"ID nebo adresa záznamu (people/…) z výsledku hledání."}'
        .'},"required":["person_id"]}';

    public function __construct(private CommandCards $cards, private ErasePersonCommand $command) {}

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

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->card($call, $run), self::FAILED, ['person_id'], cardInResult: true);
    }

    /** Karta z ověřeného vstupu, ve firmě tahu; text karty je příkazu. */
    private function card(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $person = PersonTargets::byId($call);
        if ($person === null) {
            return ToolOutcome::error(self::FIND_PERSON);
        }
        $input = $this->command->input($person->id);
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        try {
            $this->command->validate($input, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
        }

        return new Deferral($subject, (string) $this->command->text($input), new CommandCall(ErasePersonCommand::NAME, $input));
    }
}
