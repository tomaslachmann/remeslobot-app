<?php

namespace App\Domain\Proposals\Execution;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RecordCommandStep;
use App\Domain\Proposals\Actions\SettleProposal;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CommandSignature;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Commands\UndoesOnRefusal;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalCommandStepExecuted;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RefusableType;
use App\Domain\Proposals\Types\Settlement;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use LogicException;

/**
 * Deterministický exekutor návrhů (ADR 0041, návrh §2.4): konzument logu, takže rozhodnutí
 * vyřídí i po pádu. Vznik návrhu zapíše do deníku jako „navrhl“. Po odpovědi provede odložený
 * příkaz, který vrátí modul druhu (za aktéra, kterého zvolí modul příkazu, pod výslovným stropem
 * verdiktu schváleného příkazu, {@see VerdictCeiling::explicit()}), zapíše krok
 * do deníku a vloží do subjektu návrhu událost `proposal.settled`; po stažení jen „zahodil“
 * a událost. Každý zápis je samostatný příkaz s klíčem odvozeným z ID návrhu, takže opakované
 * zpracování nic neprovede dvakrát; výjimka v příkazu vrátí celou transakci konzumenta a událost
 * se zpracuje znovu, kromě agregátu, který mezitím zmizel: ten je odmítnutí ({@see MissingAggregateRejection}).
 * Podle druhu návrhu ani příkazu se nevětví.
 *
 * Příkaz po krocích ({@see StepwiseCommand}, #352, D7) provede po jednom kroku příkazu: každý ve vlastní
 * transakci konzumenta s klíčem `proposal:{id}:command` (první) a `proposal:{id}:command:{n}` (další). Po kroku
 * příkazu, za kterým další čeká, zapíše krok deníku `did` s příkazem kroku a jeho záznamem (D7: nic se neztratí
 * potichu, deník i myšlení vidí, že dřívější krok platí; review #1319 S2) a `proposal.command_step_executed`; další
 * krok příkazu provede až na tu událost. Návrh vyřídí po posledním kroku příkazu, nebo po prvním, který neprošel
 * (dřívější platí, výsledek `failed`); krok deníku vyřízení nese výsledek a pořadí (`step`) kroku příkazu, kterým
 * provedení skončilo.
 */
final readonly class ProposalExecutor implements Consumer
{
    public function __construct(
        private Actions $actions,
        private Steps $steps,
        private ProposalTypes $types,
        private DeferredCommands $commands,
    ) {}

    public function name(): string
    {
        return 'proposals.executor';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        match (true) {
            $event->is(ProposalRaised::class) => $this->proposed($this->proposal($event)),
            $event->is(ProposalAnswered::class) => $this->answered($this->proposal($event), 0),
            $event->is(ProposalCommandStepExecuted::class) => $this->answered($this->proposal($event), self::step($event) + 1),
            $event->is(ProposalWithdrawn::class) => $this->withdrawn($this->proposal($event), $event),
            default => null,
        };
    }

    private function proposed(Proposal $proposal): void
    {
        $this->steps->record(
            Actor::system($proposal->company_id),
            new RecordStep(StepKind::Proposed, $proposal->id, turnId: $proposal->turn_id),
            "proposal:{$proposal->id}:step:proposed",
        );
    }

    /** Vyřídí odpověď od kroku `$step` příkazu (u příkazu bez kroků jediného). */
    private function answered(Proposal $proposal, int $step): void
    {
        // Obsah vyprázdnil výmaz člověka (#296): co se mělo provést, už návrh neříká. Neprovede se nic a návrh se vyřídí
        // jako neprovedený; kroky příkazu provedené dřív platí. Kartu, která výmaz sama spustila, exekutor četl dřív.
        if ($proposal->erased()) {
            $this->settle($proposal, new Settlement(SettlementOutcome::Failed));

            return;
        }
        try {
            $settlement = $this->types->get($proposal->type)->settle($proposal);
        } catch (Rejection $rejection) {
            // Obsah i odpověď prošly validací při vzniku a odpovědi; odmítnutí tady je porušený
            // invariant, ne odpověď pro klienta. Konzument transakci vrátí a událost zopakuje.
            throw new LogicException("Návrh {$proposal->id} nejde vyřídit: {$rejection->getMessage()}", previous: $rejection);
        }
        if ($settlement->command === null) {
            $this->settle($proposal, $settlement, undone: $settlement->outcome === SettlementOutcome::Declined ? $this->undone($proposal, $proposal->answered_by) : null);

            return;
        }
        $steps = $this->stepsOf($settlement->command);
        $call = $steps[$step] ?? throw new LogicException("Návrh {$proposal->id} nemá krok příkazu {$step}.");
        $executed = $this->execute($proposal, $call, $step === 0 ? "proposal:{$proposal->id}:command" : "proposal:{$proposal->id}:command:{$step}");
        $order = count($steps) > 1 ? ['step' => $step] : [];

        if ($executed->result->ok() && isset($steps[$step + 1])) {
            $this->steps->record(
                Actor::system($proposal->company_id),
                new RecordStep(StepKind::Did, $proposal->id, $call->name, [...self::outcome($executed), ...$order], $executed->companyInvocationId(), $proposal->turn_id),
                "proposal:{$proposal->id}:step:command:{$step}",
            );
            $this->actions->run(Actor::system($proposal->company_id), new RecordCommandStep($proposal->id, $step), "proposal:{$proposal->id}:command:{$step}:executed");

            return;
        }
        $this->settle($proposal, $settlement, command: $executed, order: $order);
    }

    /** @return array{outcome: string, reason: string|null} */
    private static function outcome(ExecutedCommand $command): array
    {
        return ['outcome' => $command->result->outcome->value, 'reason' => $command->result->reason];
    }

    /**
     * Povolení, které řemeslník dal s odpovědí („příště se neptat“, {@see Answer::ALLOW}, #488): stopa v kroku vyřízení.
     *
     * @return array{allowed?: mixed}
     */
    private static function allowed(Proposal $proposal): array
    {
        return isset($proposal->answer[Answer::ALLOW]) ? ['allowed' => $proposal->answer[Answer::ALLOW]] : [];
    }

    /**
     * Kroky příkazu v pořadí provedení; příkaz bez kroků je jediný krok.
     *
     * @return non-empty-list<CommandCall>
     */
    private function stepsOf(CommandCall $call): array
    {
        $module = $this->commands->get($call->name);

        return $module instanceof StepwiseCommand ? $module->steps($call->input) : [$call];
    }

    private static function step(StoredEvent $event): int
    {
        $step = $event->payload['step'] ?? null;

        return is_int($step) ? $step : throw new LogicException("Událost {$event->id} nemá krok příkazu.");
    }

    /**
     * `successor_id` je stopa v deníku; aplikace stopu „staženo, nahrazeno novější otázkou“ čte ze dne rozhovoru. Kód důvodu
     * stažení ({@see Proposal::$withdrawal}, třeba `invoice_changed`) jde do kroku jako `withdrawn_because`: Bára ve složce
     * uvidí, proč karta zmizela, ne jen „zahodila“ (živá zkouška #2074). Ne `reason`: ten u kroku „zahodil“ k návrhu znamená,
     * proč neprošel schválený příkaz ({@see FailedSteps::reason()}), a stažení by se četlo jako selhání. Potvrzené zrušení
     * (stáhl ho řemeslník) je jeho odmítnutí ({@see self::undone()}), stažení parťákem ne.
     */
    private function withdrawn(Proposal $proposal, StoredEvent $event): void
    {
        $trace = array_filter(['successor_id' => $proposal->successorId(), 'withdrawn_because' => $proposal->withdrawal['reason'] ?? null], fn (?string $value) => $value !== null);
        $undone = ActorKind::tryFrom($event->actorKind) === ActorKind::Tradesman ? $this->undone($proposal, $event->actorId) : null;
        $this->settle($proposal, Settlement::withdrawn(), $trace === [] ? null : $trace, undone: $undone);
    }

    /**
     * Řemeslník `$refusedBy` řekl ne: příkaz karty ({@see RefusableType}) vrátí, co kvůli němu vzniklo ({@see UndoesOnRefusal}).
     * Příkaz bez téhle schopnosti a karta bez příkazu nic nevrací.
     */
    private function undone(Proposal $proposal, ?string $refusedBy): ?Result
    {
        $type = $this->types->find($proposal->type);
        $call = $type instanceof RefusableType ? $type->refusedCall($proposal) : null;
        $module = $call === null ? null : $this->commands->find($call->name);
        if ($call === null || ! $module instanceof UndoesOnRefusal || $refusedBy === null) {
            return null;
        }
        $refused = self::decided($proposal, $call, $refusedBy, "proposal:{$proposal->id}:refused");

        return $module->refused($module->actor($refused)->under(VerdictCeiling::explicit()), $refused);
    }

    /**
     * @param  array{successor_id?: string, withdrawn_because?: string}|null  $trace
     * @param  array{step?: int}  $order  pořadí kroku příkazu, kterým provedení řetězu skončilo
     * @param  Result|null  $undone  co se s odmítnutím vrátilo; krok „zahodil“ na záznam odkáže
     */
    private function settle(Proposal $proposal, Settlement $settlement, ?array $trace = null, ?ExecutedCommand $command = null, array $order = [], ?Result $undone = null): void
    {
        $stepKind = $settlement->stepKind($command?->result);
        $step = $stepKind === null ? null : $this->steps->record(
            Actor::system($proposal->company_id),
            new RecordStep(
                $stepKind,
                $proposal->id,
                $settlement->command?->name,
                $command === null ? $trace : [...self::outcome($command), ...$order, ...self::allowed($proposal)],
                $command?->companyInvocationId() ?? ($undone?->ok() === true ? $undone->invocationId : null),
                $proposal->turn_id,
            ),
            "proposal:{$proposal->id}:step:settled",
        );
        $stepId = $step?->data['step_id'] ?? null;

        $this->actions->run(
            Actor::system($proposal->company_id),
            new SettleProposal($proposal->id, $settlement->outcome($command?->result), is_string($stepId) ? $stepId : null),
            "proposal:{$proposal->id}:settle",
        );
    }

    private function execute(Proposal $proposal, CommandCall $call, string $key): ExecutedCommand
    {
        $module = $this->commands->get($call->name);
        $approved = self::decided($proposal, $call, $proposal->answered_by ?? throw new LogicException("Návrh {$proposal->id} nemá, kdo souhlasil."), $key);
        // Řemeslník souhlasil s konkrétním příkazem: strop nastaví výslovně, ne brána (#344).
        $actor = $module->actor($approved)->under(VerdictCeiling::explicit());

        if (CommandSignature::required($module, $call->input) && ! self::signer($actor, $approved)) {
            throw new LogicException("Příkaz {$call->name} vyžaduje podpis, musí běžet za toho, kdo souhlasil.");
        }

        // Agregát, který mezitím zmizel, je odmítnutí karty, ne chyba k opakování (#1874).
        return new ExecutedCommand($actor, MissingAggregateRejection::of($module, $approved, fn () => $module->execute($actor, $approved)));
    }

    /** Příkaz karty, o kterém rozhodl `$by`, pod klíčem `$key`. */
    private static function decided(Proposal $proposal, CommandCall $call, string $by, string $key): ApprovedCommand
    {
        return new ApprovedCommand(
            $proposal->company_id,
            $by,
            $proposal->id,
            $proposal->payload_hash,
            new SubjectRef($proposal->subject_type, $proposal->subject_id),
            $call->input,
            $proposal->answer ?? [],
            $key,
            $proposal->signature,
        );
    }

    /**
     * Běží příkaz s podpisem za toho, kdo souhlasil? Podpis patří jeho zařízení: řemeslník ve firmě návrhu, nebo on sám
     * jako uživatel u změny jeho vlastních dat (odhlášení cizího zařízení, #1633).
     */
    private static function signer(Actor $actor, ApprovedCommand $approved): bool
    {
        return $actor->id === $approved->approvedBy
            && ($actor->kind === ActorKind::User || ($actor->kind === ActorKind::Tradesman && $actor->companyId === $approved->companyId));
    }

    private function proposal(StoredEvent $event): Proposal
    {
        return Proposal::query()->findOrFail($event->aggregateId);
    }
}
