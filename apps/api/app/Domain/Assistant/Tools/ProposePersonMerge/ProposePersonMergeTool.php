<?php

namespace App\Domain\Assistant\Tools\ProposePersonMerge;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Actions\MergePersons;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\MergePersons\MergePersonsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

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
        .'Sloučí je až řemeslník na kartě: řekni mu, že to má ke schválení. Že jde o jednoho člověka, musí plynout z toho, co řekl řemeslník, nebo ze záznamů; '
        .'stejné jméno nestačí. Když si nejsi jistá, zeptej se ho a nenavrhuj.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"from_person_id":{"type":"string","maxLength":120,"description":"ID nebo adresa záznamu (people/…), který se sloučí do druhého a zmizí."},'
        .'"into_person_id":{"type":"string","maxLength":120,"description":"ID nebo adresa záznamu, který zůstane. Jméno zůstane jeho; když ho nemá, převezme jméno druhého. Když mají jméno oba, ten, jehož jméno chce řemeslník."}'
        .'},"required":["from_person_id","into_person_id"]}';

    public function __construct(private Actions $actions, private Proposals $proposals, private MergePersonsCommand $command) {}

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
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return ToolOutcome::ofProposal($raised, ProposeDecision::PENDING, self::FAILED);
        }
        $deferral = CompanyContext::run($run->turn->companyId, fn (): Deferral|ToolOutcome => $this->card($call, $run));

        return $deferral instanceof ToolOutcome
            ? $deferral
            : ToolOutcome::ofProposal($this->proposals->raise($run->actor(), $run->approval($call, $deferral)), ProposeDecision::PENDING, self::FAILED);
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
        if (self::pending($input, $subject)) {
            return new ToolOutcome(ProposeDecision::PENDING);
        }

        return new Deferral($subject, (string) $this->command->text($input), new CommandCall(MergePersonsCommand::NAME, $input));
    }

    /**
     * Čeká už v tomto rozhovoru karta sloučení téže dvojice, v kterémkoli směru? Druhá by po schválení první skončila
     * „nešlo to“, i když sloučení proběhlo (jako čekající návrh přiřazení, #478). Kartu v rozhovoru jiného člena
     * řemeslník nevidí, proto se hledá jen na subjektu tahu; souběh karet dvou členů skončí u druhé „nešlo to“.
     *
     * @param  array{from_person_id: string, into_person_id: string}  $input
     */
    private static function pending(array $input, SubjectRef $subject): bool
    {
        $pair = array_values($input);

        return Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', MergePersonsCommand::NAME)
            ->whereIn('payload->command->input->from_person_id', $pair)
            ->whereIn('payload->command->input->into_person_id', $pair)->exists();
    }
}
