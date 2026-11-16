<?php

namespace App\Domain\Assistant\Tools\ProposeRoomAssignment;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\AssignRoom\AssignRoomCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Návrh přiřazení místnosti bez člověka `propose_room_assignment(clues)` (#478, zakladatel: „Zeptá se, pak
 * navrhne“): když z obsahu zpráv jde poznat, kdo píše, navrhne to Bára řemeslníkovi a on potvrdí. Sama nikdy
 * nepřiřadí: z volání vznikne karta schválení s odloženým příkazem {@see AssignRoomCommand}, který po souhlasu
 * provede {@see AssignRoom} za řemeslníka. Jen v režimu zákazník; místnost je subjekt tahu, nikdy argument modelu.
 *
 * Koho navrhnout, posoudí model mimo rozhovor se zákazníkem ({@see RoomAssignmentMatch}). Tah se jméno ani
 * zakázky možného člověka nedozví a nepozná ani, jestli shoda byla: výsledek volání je pro shodu, neshodu i čekající
 * návrh stejný ({@see HANDED_OVER}) a karta přiřazení nemění vynucení odpovědi (`CustomerMode`). Neznámému tak nic
 * neprozradí. Bez přesvědčivé shody návrh nevznikne a místnost zůstane bez člověka.
 *
 * Zeptat se neznámého jde jen v místnosti, kam jde odepsat; dnes žádná taková není a funguje jen návrh.
 * TODO(#244): „zeptá se“ začne platit s odesíláním e-mailu ({@see CustomerOutbox::answersUnknown()}).
 *
 * TODO(#477): karta na `RoomAssigned` (ruční přiřazení) nezmizí: řemeslník dál vidí starý návrh, ten po vrácení
 * přiřazení blokuje nový a jeho schválení pak místnost přiřadí navrženému. Dokud místnost člověka má, skončí
 * schválení `room_already_assigned` ({@see AssignRoomCommand}). Stáhnout kartu při přiřazení patří k #477.
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`, jako `relay_customer_note`): zakládá jen kartu.
 */
final readonly class ProposeRoomAssignmentTool implements TurnTool
{
    public const string NAME = 'propose_room_assignment';

    public const int MAX_CLUES_LENGTH = 500;

    /**
     * Jediný výsledek pro shodu, neshodu i už čekající návrh (review #1116 S1): z něj ani z dalšího průběhu tahu
     * nejde poznat, jestli firma někoho takového zná, takže to neznámý nevyzkouší ani opakovaným psaním.
     */
    public const string HANDED_OVER = 'Řemeslník případný návrh posoudí; kdo to je a jestli vůbec někdo, nevíš a místnost zůstává bez člověka. '
        .'O jiných lidech nic neříkej ani nepotvrzuj a pokračuj; když se zákazník nepředstavil, zeptej se, s kým mluvíš.';

    public const string HAS_PERSON = 'Místnost už svého člověka má, není co navrhovat.';

    public const string NO_CLUES = 'Bez vodítka nic nenavrhuj. Pošli, podle čeho by řemeslník pisatele poznal.';

    private const string FAILED = 'Návrh nešel založit';

    private const string DESCRIPTION = 'Navrhne řemeslníkovi, kdo píše, když ve scénáři nevíš, kdo to je (person je null). '
        .'Pošli, co o sobě pisatel ve zprávách řekl a podle čeho by ho řemeslník poznal: jméno, zakázku, adresu nebo místo. '
        .'Koho to popisuje, posoudí kontrola stranou a návrh dostane jen řemeslník; jméno se nedozvíš. Bez vodítka nevolej. '
        .'Volej dřív než reply_customer: odpovědí tah končí.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"clues":{"type":"string","maxLength":'.self::MAX_CLUES_LENGTH.',"description":"Podle čeho pisatele poznat, jeho slovy. Nic nepřidávej ani nedomýšlej."}'
        .'},"required":["clues"]}';

    /** Věta karty: co pisatel napsal a koho Bára navrhuje (celé jméno, nebo identifikátor). */
    private const string CARD = 'Píše někdo, koho neznám: „%s“. Myslím, že je to %s. Mám zprávy přiřadit k tomuto člověku?';

    /** Kandidát bez jména i kontaktu (nabídnutý jen podle zakázky). */
    private const string UNNAMED = 'člověk bez jména a kontaktu';

    public function __construct(private Actions $actions, private Proposals $proposals) {}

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
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return ToolOutcome::ofProposal($raised, self::HANDED_OVER, self::FAILED);
        }
        $turn = $run->turn;
        $subject = app(TurnSubjects::class)->proposalSubjectOf($turn);
        $refusal = CompanyContext::run($turn->companyId, fn (): ?ToolOutcome => $this->refusal($subject));
        if ($refusal !== null) {
            return $refusal;
        }
        $clues = trim(is_string($call->input['clues'] ?? null) ? $call->input['clues'] : '');
        if ($clues === '') {
            return ToolOutcome::error(self::NO_CLUES);
        }
        // Z kontejneru až při volání: port modelu je z konfigurace (`--model` eval sady).
        $person = app(RoomAssignmentMatch::class)->candidate($turn->companyId, $clues);
        if ($person === null) {
            return new ToolOutcome(self::HANDED_OVER);
        }
        $card = new Deferral($subject, $this->sentence($turn, $person, $clues), new CommandCall(AssignRoomCommand::NAME, ['person_id' => $person->id]));

        return ToolOutcome::ofProposal($this->proposals->raise($run->actor(), $run->approval($call, $card)), self::HANDED_OVER, self::FAILED);
    }

    /**
     * Proč tu návrh nevznikne: místnost člověka má, nebo už jeden návrh čeká. Čte ve firmě tahu.
     */
    private function refusal(SubjectRef $subject): ?ToolOutcome
    {
        if (RoomCustomer::of($subject->id) !== null) {
            return ToolOutcome::error(self::HAS_PERSON);
        }
        $pending = Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', AssignRoomCommand::NAME)->exists();

        return $pending ? new ToolOutcome(self::HANDED_OVER) : null;
    }

    /**
     * Věta karty s celým jménem i kontaktem z databáze, ať řemeslník stejná příjmení rozezná dřív, než ťukne.
     *
     * TODO(#296): věta je kopie osobních údajů v obsahu návrhu a ve vstupu `RaiseProposal` v `action_invocations`; výmaz člověka je musí smazat.
     */
    private function sentence(AssistantTurn $turn, Person $person, string $clues): string
    {
        $who = CompanyContext::run($turn->companyId, function () use ($person): string {
            $person->loadMissing('identifiers');

            return implode(', ', array_filter([$person->display_name, $person->shownIdentifier()], fn (?string $part) => $part !== null));
        });

        return sprintf(self::CARD, $clues, $who === '' ? self::UNNAMED : $who);
    }
}
