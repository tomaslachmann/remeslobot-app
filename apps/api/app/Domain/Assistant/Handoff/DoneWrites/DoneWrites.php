<?php

namespace App\Domain\Assistant\Handoff\DoneWrites;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\DecisionCardType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Throwable;

/**
 * Co tah před neúspěchem stihl (#1726): pole karty předání, která řemeslníkovi řeknou, co už je hotové, aby to nezopakoval
 * (třeba náklad bez bloku v rozhovoru). Skládá je kód ze záznamů kroků tahu, ne model:
 *
 * - `done_writes`: jedna věta na úspěšný zápis, kterou dodá modul nástroje ({@see WriteSummary}); čtení se nevypisují;
 * - `waiting_cards`: id karet k rozhodnutí ({@see DecisionCardType}, ne oznámení), které tah založil a které pořád čekají
 *   ({@see ProposalStatus::open()}; stažená karta nečeká); předání na ně odkáže a nezdvojí je.
 *
 * Prázdné pole se do karty nepíše, takže karta tahu, který nic neudělal, je jako dřív. Deník je stopa, ne podmínka předání:
 * když se čtení nepovede, zaloguje se a předání vznikne bez přehledu.
 */
final readonly class DoneWrites
{
    public const string WRITES = 'done_writes';

    public const string CARDS = 'waiting_cards';

    public function __construct(private TurnJournal $journal, private WriteSummaries $summaries, private Actions $actions, private ProposalTypes $types) {}

    /**
     * Neprázdná pole karty pro tah `$turn`.
     *
     * @return array{done_writes?: list<string>, waiting_cards?: list<string>}
     */
    public function fields(AssistantTurn $turn): array
    {
        try {
            $results = array_values(array_filter($this->journal->steps($turn)->toolResults(), fn (TurnStepRecord $step): bool => ! $step->is_error));
            $fields = [self::WRITES => $this->sentences($turn, $results), self::CARDS => $this->cards($turn, $results)];
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return array_filter($fields, fn (array $list): bool => $list !== []);
    }

    /**
     * @param  list<TurnStepRecord>  $results
     * @return list<string>
     */
    private function sentences(AssistantTurn $turn, array $results): array
    {
        $sentences = [];
        foreach ($results as $step) {
            $invocationId = $step->action_invocation_id;
            $module = $this->summaries->find((string) $step->tool_name);
            if ($invocationId === null || $module === null) {
                continue;
            }
            try {
                $result = $this->actions->outcomeOf(Actor::assistant($turn->companyId), $invocationId);
                $sentence = $result === null || ! $result->ok() ? null : CompanyContext::run($turn->companyId, fn () => $module->sentence($result, $turn));
            } catch (Throwable $e) {
                // Selhání jednoho modulu nezahodí věty ostatních zápisů ani čekající karty.
                report($e);
                $sentence = null;
            }
            if ($sentence !== null) {
                $sentences[$invocationId] = $sentence;
            }
        }

        return array_values($sentences);
    }

    /**
     * @param  list<TurnStepRecord>  $results
     * @return list<string>
     */
    private function cards(AssistantTurn $turn, array $results): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (TurnStepRecord $step): ?string => $step->proposal_id, $results))));
        $decisions = array_map(fn ($type): string => $type->name(), array_filter($this->types->all(), fn ($type): bool => $type instanceof DecisionCardType));

        if ($ids === []) {
            return [];
        }
        /** @var list<string> $waiting */
        $waiting = CompanyContext::run($turn->companyId, fn () => Proposal::query()->whereIn('id', $ids)->whereIn('type', $decisions)->whereIn('status', ProposalStatus::open())->whereNull('outcome')->orderBy('created_at')->orderBy('id')->pluck('id')->values()->all());

        return $waiting;
    }
}
