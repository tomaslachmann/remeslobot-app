<?php

namespace App\Domain\Assistant\Tools\CommandCards;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Collection;

/**
 * Společná kostra nástrojů `propose_*`, které samy zakládají kartu schválení s odloženým příkazem (`RaiseProposal`):
 * sloučení lidí, fakturační údaje. Obnovený tah návrh znovu neskládá (karta založená klíčem volání čeká, i když ji
 * řemeslník mezitím vyřídil), kartu skládá nástroj ve firmě tahu a co se stalo, řekne modelu jednou větou.
 * Čekající karty téhož příkazu na subjektu tahu najde {@see pending()}; co s nimi, rozhoduje nástroj: buď novou kartu
 * nezaloží, nebo jimi novou kartu nahradí (`$replaces`), aby na řemeslníka nikdy nečekaly dvě.
 */
final readonly class CommandCards
{
    public function __construct(private Actions $actions, private Proposals $proposals) {}

    /**
     * Karta z `$card`, nebo výsledek pro model, proč nevznikla. Karty z `$replaces` se před založením nové stáhnou,
     * každá pod klíčem odvozeným z klíče volání: obnovený tah je nestáhne podruhé a kartu dosloží. Obojí se skládá
     * ve firmě tahu, příkazy běží až mimo její transakci.
     *
     * @param  Closure(): (Deferral|ToolOutcome)  $card
     * @param  string  $failed  začátek věty pro model, když návrh založit nešlo
     * @param  (Closure(Deferral): Collection<int, Proposal>)|null  $replaces  čekající karty, které nová nahrazuje
     */
    public function raise(ToolCall $call, ToolRun $run, Closure $card, string $failed, ?Closure $replaces = null): ToolOutcome
    {
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return ToolOutcome::ofProposal($raised, ProposeDecision::PENDING, $failed);
        }
        [$deferral, $replaced] = CompanyContext::run($run->turn->companyId, function () use ($card, $replaces): array {
            $deferral = $card();

            return [$deferral, $deferral instanceof Deferral && $replaces !== null ? $replaces($deferral) : new Collection];
        });
        if ($deferral instanceof ToolOutcome) {
            return $deferral;
        }
        foreach ($replaced as $old) {
            $this->proposals->withdraw($run->actor(), $old->id, "{$run->idempotencyKey}:replaces:{$old->id}");
        }

        return ToolOutcome::ofProposal($this->proposals->raise($run->actor(), $run->approval($call, $deferral)), ProposeDecision::PENDING, $failed);
    }

    /**
     * Čekající karty příkazu `$command` na subjektu tahu, jejichž vstup má v každém poli `$inputIn` jednu z hodnot.
     * Jen na subjektu tahu: kartu v rozhovoru jiného člena řemeslník nevidí. Volá se ve firmě tahu.
     *
     * @param  array<string, list<string>>  $inputIn
     * @return Collection<int, Proposal>
     */
    public static function pending(SubjectRef $subject, string $command, array $inputIn): Collection
    {
        $query = Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', $command);
        foreach ($inputIn as $field => $values) {
            $query->whereIn("payload->command->input->{$field}", $values);
        }

        return $query->orderBy('created_at')->get();
    }
}
