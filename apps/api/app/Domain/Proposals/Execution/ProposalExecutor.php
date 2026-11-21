<?php

namespace App\Domain\Proposals\Execution;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\SettleProposal;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Actions\RecordExecutedStep;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalStepExecuted;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\ProposalTypes;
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
 * se zpracuje znovu. Podle druhu návrhu ani příkazu se nevětví.
 *
 * Příkaz po krocích ({@see StepwiseCommand}, #352, D7) provede po jednom kroku: každý krok ve vlastní
 * transakci konzumenta s klíčem `proposal:{id}:command` (první) a `proposal:{id}:command:{n}` (další). Po
 * kroku, za kterým další čeká, zapíše `proposal.step_executed` a další krok provede až na tu událost. Návrh
 * vyřídí po posledním kroku, nebo po prvním, který neprošel (dřívější platí, výsledek `failed`); krok v deníku
 * nese výsledek kroku, kterým provedení skončilo.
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
            $event->is(ProposalStepExecuted::class) => $this->answered($this->proposal($event), self::step($event) + 1),
            $event->is(ProposalWithdrawn::class) => $this->withdrawn($this->proposal($event)),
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
        try {
            $settlement = $this->types->get($proposal->type)->settle($proposal);
        } catch (Rejection $rejection) {
            // Obsah i odpověď prošly validací při vzniku a odpovědi; odmítnutí tady je porušený
            // invariant, ne odpověď pro klienta. Konzument transakci vrátí a událost zopakuje.
            throw new LogicException("Návrh {$proposal->id} nejde vyřídit: {$rejection->getMessage()}", previous: $rejection);
        }
        if ($settlement->command === null) {
            $this->settle($proposal, $settlement);

            return;
        }
        $steps = $this->stepsOf($settlement->command);
        $call = $steps[$step] ?? throw new LogicException("Návrh {$proposal->id} nemá krok {$step}.");
        $executed = $this->execute($proposal, $call, $step === 0 ? "proposal:{$proposal->id}:command" : "proposal:{$proposal->id}:command:{$step}");

        if ($executed->result->ok() && isset($steps[$step + 1])) {
            $this->actions->run(Actor::system($proposal->company_id), new RecordExecutedStep($proposal->id, $step), "proposal:{$proposal->id}:step:{$step}:executed");

            return;
        }
        $this->settle($proposal, $settlement, command: $executed);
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

        return is_int($step) ? $step : throw new LogicException("Událost {$event->id} nemá krok.");
    }

    /** `successor_id` je stopa v deníku; aplikace stopu „staženo, nahrazeno novější otázkou“ čte ze dne rozhovoru. */
    private function withdrawn(Proposal $proposal): void
    {
        $successor = $proposal->successorId();
        $this->settle($proposal, Settlement::withdrawn(), $successor === null ? null : ['successor_id' => $successor]);
    }

    /** @param array{successor_id: string}|null $trace */
    private function settle(Proposal $proposal, Settlement $settlement, ?array $trace = null, ?ExecutedCommand $command = null): void
    {
        $stepKind = $settlement->stepKind($command?->result);
        $step = $stepKind === null ? null : $this->steps->record(
            Actor::system($proposal->company_id),
            new RecordStep(
                $stepKind,
                $proposal->id,
                $settlement->command?->name,
                $command === null ? $trace : ['outcome' => $command->result->outcome->value, 'reason' => $command->result->reason],
                $command?->companyInvocationId(),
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
        $approved = new ApprovedCommand(
            $proposal->company_id,
            $proposal->answered_by ?? throw new LogicException("Návrh {$proposal->id} nemá, kdo souhlasil."),
            $proposal->id,
            $proposal->payload_hash,
            new SubjectRef($proposal->subject_type, $proposal->subject_id),
            $call->input,
            $proposal->answer ?? [],
            $key,
            $proposal->signature,
        );
        // Řemeslník souhlasil s konkrétním příkazem: strop nastaví výslovně, ne brána (#344).
        $actor = $module->actor($approved)->under(VerdictCeiling::explicit());

        if ($module->requiresSignature() && ($actor->kind !== ActorKind::Tradesman || $actor->id !== $approved->approvedBy || $actor->companyId !== $approved->companyId)) {
            throw new LogicException("Příkaz {$call->name} vyžaduje podpis, musí běžet za řemeslníka, který souhlasil.");
        }

        return new ExecutedCommand($actor, $module->execute($actor, $approved));
    }

    private function proposal(StoredEvent $event): Proposal
    {
        return Proposal::query()->findOrFail($event->aggregateId);
    }
}
