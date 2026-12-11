<?php

namespace App\Domain\Assistant\Tools\ProposePersonMerge;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Actions\MergePersons;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\MergePersons\MergePersonsCommand;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Návrh sloučení dvou záznamů téhož člověka `propose_person_merge(from_person_id, into_person_id)` (#1113,
 * zakladatel 16. 11. 2026: „Bára navrhne, vy potvrdíte“). Stejný vzor jako návrh přiřazení místnosti (#478):
 * Bára sama nikdy nesloučí, z volání vznikne karta schválení s odloženým příkazem {@see MergePersonsCommand},
 * který po souhlasu provede {@see MergePersons} za řemeslníka. Ruční sloučení v aplikaci se nedělá.
 *
 * Jen v režimu řemeslník: zákazník sloučení nezaloží ani nenavrhne a Hlídač s nikým nemluví. Kdo je kdo, pozná
 * model (ADR 0041); kód shodu nehádá, jen ověří, že oba lidé jsou ve firmě, nejsou sloučení a nejsou tentýž
 * záznam. Druhou kartu téže dvojice, dokud první čeká, nezaloží. Staré ID sloučeného z dřívějšího výsledku
 * vede na výsledného ({@see PersonTargets::byId()}), kartu řemeslník posoudí se jmény z databáze.
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`, jako `propose_room_assignment`): zakládá jen kartu.
 */
final readonly class ProposePersonMergeTool implements TurnTool
{
    public const string NAME = 'propose_person_merge';

    public const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string FIND_PERSONS = self::NOT_PROPOSED.'oba lidi ke sloučení ve firmě nenajdu. Do from_person_id a into_person_id patří ID nebo adresa záznamu (people/…), '
        .'ne jméno ani telefon. Najdeš je nástrojem '.SearchRecordsTool::NAME.': jméno nebo číslo do query a do kinds people.';

    private const string FAILED = 'Návrh nešel založit';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi sloučení dvou záznamů, které patří jednomu člověku (třeba jeden má jméno, druhý jen jiné číslo téhož člověka). '
        .'Sloučí je až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE.' Že jde o jednoho člověka, musí plynout z toho, co řekl řemeslník, nebo ze záznamů; '
        .'stejné jméno nestačí. Když si nejsi jistá, zeptej se ho a nenavrhuj. '
        .'ID obou záznamů vezmi z výsledku hledání, i z dřívějšího tahu; znovu je nehledej.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"from_person_id":{"type":"string","maxLength":120,"description":"ID nebo adresa záznamu (people/…) z výsledku hledání, který se sloučí do druhého a zmizí."},'
        .'"into_person_id":{"type":"string","maxLength":120,"description":"ID nebo adresa záznamu, který zůstane. Jméno zůstane jeho; když ho nemá, převezme jméno druhého. Když mají jméno oba, ten, jehož jméno chce řemeslník."}'
        .'},"required":["from_person_id","into_person_id"]}';

    public function __construct(private CommandCards $cards, private MergePersonsCommand $command) {}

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
     * Karta sloučení, nebo proč nevznikla. Obnovený tah návrh znovu neskládá: karta založená týmž klíčem čeká,
     * i když ji řemeslník mezitím vyřídil.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->card($call, $run), self::FAILED, cardInResult: true);
    }

    /** Karta z ověřeného vstupu, ve firmě tahu; text karty je příkazu. */
    private function card(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $from = PersonTargets::byId($call, 'from_person_id');
        $into = PersonTargets::byId($call, 'into_person_id');
        if ($from === null || $into === null) {
            return ToolOutcome::error(self::FIND_PERSONS);
        }
        $input = ['from_person_id' => $from->id, 'into_person_id' => $into->id];
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        try {
            $this->command->validate($input, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
        }
        // Čeká už v tomto rozhovoru karta téže dvojice, v kterémkoli směru? Druhá by po schválení první skončila
        // „nešlo to“, i když sloučení proběhlo (jako čekající návrh přiřazení, #478). Souběh karet dvou členů skončí
        // u druhé „nešlo to“.
        $pair = array_values($input);
        $waiting = CommandCards::pending($subject, MergePersonsCommand::NAME, ['from_person_id' => $pair, 'into_person_id' => $pair])->first();
        if ($waiting !== null) {
            // Výsledek nese text té čekající karty, i když ji Bára poslala obráceně (#1696).
            return CardInResult::waiting((new ToolOutcome(ProposeDecision::PENDING))->waitingCard($waiting->id), $waiting);
        }

        return new Deferral($subject, (string) $this->command->text($input), new CommandCall(MergePersonsCommand::NAME, $input));
    }
}
