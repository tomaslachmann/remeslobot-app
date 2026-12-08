<?php

namespace App\Domain\Proposals\Execution;

use App\Domain\Actions\Outcome;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Co z deníku říct o neprovedeném schváleném příkazu (#352, review #1322 kolo 2 S1): důvod, proč neprošel, a u řetězu
 * ({@see ProposalExecutor}) i kroky příkazu, které před ním prošly a platí. Jedno místo pro všechny druhy návrhů
 * i řetězy, podle druhu ani příkazu se nevětví. Čte ve firmě z kontextu volajícího.
 */
final readonly class FailedSteps
{
    /** Důvod konfliktu verze, který řemeslník i Bára slyší místo technické zprávy s názvem třídy a ID. */
    public const string CHANGED_MEANWHILE = 'mezitím se to změnilo.';

    public function __construct(private Steps $steps) {}

    /**
     * Důvod neprovedeného příkazu z výsledku kroku „zahodil“; bez důvodu `null`.
     *
     * @param  array<string, mixed>|null  $result
     */
    public static function reason(?array $result): ?string
    {
        $reason = ($result['outcome'] ?? null) === Outcome::Conflict->value ? self::CHANGED_MEANWHILE : ($result['reason'] ?? null);

        return is_string($reason) ? $reason : null;
    }

    /**
     * Důvod neprovedení u návrhů `$proposalIds` z kroku „zahodil“, i u návrhu s jedním příkazem: výsledek karty od systému
     * nemá větu rozhodnutí, která by důvod nesla (#1820). Návrh bez důvodu chybí.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, array{failure_reason: string}> podle ID návrhu
     */
    public function reasons(array $proposalIds): array
    {
        $reasons = [];
        foreach ($proposalIds === [] ? [] : $this->steps->log()->whereIn('proposal_id', $proposalIds)->where('kind', StepKind::Discarded->value)->get() as $step) {
            /** @var AssistantStep $step */
            $reason = self::reason($step->result);
            if ($reason !== null && $step->proposal_id !== null) {
                $reasons[$step->proposal_id] = ['failure_reason' => $reason];
            }
        }

        return $reasons;
    }

    /**
     * Řetězy mezi návrhy `$proposalIds`, které skončily neprovedeným krokem: příkazy kroků, které prošly
     * (`done_steps`, v pořadí), a důvod kroku, kterým provedení skončilo (`failure_reason`). Návrh s jedním
     * příkazem tu chybí, jeho důvod nese slovo rozhodnutí.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, array{done_steps: list<string>, failure_reason?: string}> podle ID návrhu
     */
    public function ofChains(array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }
        $journal = $this->steps->log()->whereIn('proposal_id', $proposalIds)
            ->whereIn('kind', [StepKind::Did->value, StepKind::Discarded->value])
            ->orderBy('created_at')->orderBy('id')->get();

        $done = [];
        $failed = [];
        foreach ($journal as $step) {
            /** @var AssistantStep $step */
            if (! is_int($step->result['step'] ?? null) || $step->proposal_id === null) {
                continue;
            }
            if ($step->kind === StepKind::Discarded) {
                $failed[$step->proposal_id] = self::reason($step->result);
            } elseif ($step->deferred_command !== null) {
                $done[$step->proposal_id][] = $step->deferred_command;
            }
        }

        $chains = [];
        foreach ($failed as $proposalId => $reason) {
            $chains[$proposalId] = ['done_steps' => $done[$proposalId] ?? [], ...($reason === null ? [] : ['failure_reason' => $reason])];
        }

        return $chains;
    }
}
