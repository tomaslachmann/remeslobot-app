<?php

namespace App\Domain\Proposals\Execution;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\FailureFactsType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Co vyřízení karty doopravdy udělalo, jako data pro model (ADR 0049 zásada 4, #1820): jakou cestou řemeslník odpověděl
 * (`via`), který příkaz exekutor provedl (`command`: jméno, `done`, co o sobě příkaz řekne přes {@see ReportsOutcome},
 * proč neprošel a které kroky řetězu před tím platí), a u karty, která žádný příkaz neprovedla (zamítnutí, otázka,
 * oznámení), výslovně {@see self::RECORDED_ONLY}. Čte se z karty a deníku kroků, nic z toho není věta za člověka.
 * Jedno místo pro všechny druhy karet; podle druhu ani příkazu se nevětví. Čte ve firmě z kontextu volajícího.
 */
final readonly class CardEffects
{
    /** Karta bez provedeného příkazu: odpověď je jen zapsaná, nic neodešlo a nic se nezměnilo. */
    public const array RECORDED_ONLY = ['recorded' => true, 'sent' => false, 'changed' => false];

    public const string VIA_SIGNATURE = 'signature';

    public const string VIA_SENTENCE = 'sentence';

    public const string VIA_TAP = 'tap';

    public function __construct(private Steps $steps, private FailedSteps $failedSteps, private DeferredCommands $commands, private Actions $actions) {}

    /**
     * @param  list<Proposal>  $proposals  vyřízené karty
     * @return array<string, array<string, mixed>> podle ID karty
     */
    public function of(array $proposals): array
    {
        if ($proposals === []) {
            return [];
        }
        $ran = $this->commandSteps(array_map(fn (Proposal $proposal) => $proposal->id, $proposals));
        $failures = $this->failures(array_values(array_filter($proposals, fn (Proposal $proposal) => ($ran[$proposal->id] ?? null)?->kind === StepKind::Discarded)));

        $effects = [];
        foreach ($proposals as $proposal) {
            $step = $ran[$proposal->id] ?? null;
            $effects[$proposal->id] = array_filter([
                'via' => self::via($proposal),
                ...($step === null ? ['effect' => self::RECORDED_ONLY] : ['command' => $this->command($proposal, $step, $failures[$proposal->id] ?? [])]),
            ], fn (mixed $value) => $value !== null);
        }

        return $effects;
    }

    /**
     * Fakta k neprovedeným kartám `$failed` (#352, #823): u řetězu kroky, které prošly a platí (`done_steps`), a důvod
     * kroku, kterým provedení skončilo; k tomu, co umí říct druh karty ({@see FailureFactsType}: zákazník, neodeslaný text).
     * Jedno místo pro výsledek karty i pro odpověď řemeslníka v historii.
     *
     * @param  list<Proposal>  $failed
     * @return array<string, array{done_steps?: list<string>, failure_reason?: string, customer?: string, approved_message?: string, approved_message_truncated?: true}> podle ID karty; karta bez faktů chybí
     */
    public function failures(array $failed): array
    {
        $facts = $this->failedSteps->ofChains(array_map(fn (Proposal $proposal) => $proposal->id, $failed));
        // Z kontejneru až při čtení: slova schválení (`ApprovalWords`) čtou výsledek příkazu odsud (cyklus závislostí).
        $types = app(ProposalTypes::class);
        $groups = [];
        foreach ($failed as $proposal) {
            if ($types->find($proposal->type) instanceof FailureFactsType) {
                $groups[$proposal->type][$proposal->id] = $proposal;
            }
        }
        foreach ($groups as $name => $group) {
            $type = $types->get($name);
            if ($type instanceof FailureFactsType) {
                foreach ($type->failureFacts($group) as $proposalId => $details) {
                    $facts[$proposalId] = [...($facts[$proposalId] ?? []), ...$details];
                }
            }
        }

        return $facts;
    }

    /**
     * Co o sobě řekne provedený příkaz karty ({@see ReportsOutcome}, #1113): výsledek je v záznamu příkazu, na který
     * odkazuje krok „udělal“. Neprovedený příkaz krok „udělal“ nemá a nic nedodá; stejně tak příkaz bez záznamu.
     */
    public function report(Proposal $proposal, ReportsOutcome $command): ?string
    {
        $invocationId = $this->steps->log()->whereKey($this->steps->ofProposal($proposal->id))->value('action_invocation_id');

        return is_string($invocationId) ? $this->reported($proposal, $command, $invocationId) : null;
    }

    /** Cesta odpovědi: podpis zařízení, věta v rozhovoru (#830), jinak ťuknutí; karta bez odpovědi (stažení) žádnou. */
    private static function via(Proposal $proposal): ?string
    {
        return match (true) {
            $proposal->signature !== null => self::VIA_SIGNATURE,
            Answer::messageOf($proposal->answer ?? []) !== null => self::VIA_SENTENCE,
            $proposal->answered_by !== null => self::VIA_TAP,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $failure  fakta neprovedení ({@see self::failures()})
     * @return array<string, mixed>
     */
    private function command(Proposal $proposal, AssistantStep $step, array $failure): array
    {
        $done = $step->kind === StepKind::Did;
        $module = $this->commands->find((string) $step->deferred_command);
        $report = $done && $module instanceof ReportsOutcome && $step->action_invocation_id !== null ? $this->reported($proposal, $module, $step->action_invocation_id) : null;

        return array_filter([
            'name' => $step->deferred_command,
            'done' => $done,
            'report' => $report,
            ...$failure,
            'failure_reason' => $done ? null : FailedSteps::reason($step->result),
        ], fn (mixed $value) => $value !== null && $value !== []);
    }

    private function reported(Proposal $proposal, ReportsOutcome $command, string $invocationId): ?string
    {
        $result = $this->actions->outcomeOf(Actor::system($proposal->company_id), $invocationId);

        return $result === null ? null : $command->outcomeNote($result);
    }

    /**
     * Krok, kterým vyřízení karty skončilo, u karet, jejichž příkaz exekutor spustil: výsledek kroku nese, jak příkaz
     * dopadl (`outcome`). Zamítnutí a stažení mají krok „zahodil“ bez výsledku příkazu, příkaz neproběhl.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, AssistantStep> podle ID karty
     */
    private function commandSteps(array $proposalIds): array
    {
        $journal = $this->steps->log()->whereIn('proposal_id', $proposalIds)->whereNotNull('deferred_command')
            ->whereIn('kind', [StepKind::Did->value, StepKind::Discarded->value])
            ->orderBy('created_at')->orderBy('id')->get();
        $last = [];
        foreach ($journal as $step) {
            /** @var AssistantStep $step */
            if ($step->proposal_id !== null && isset($step->result['outcome'])) {
                $last[$step->proposal_id] = $step;
            }
        }

        return $last;
    }
}
