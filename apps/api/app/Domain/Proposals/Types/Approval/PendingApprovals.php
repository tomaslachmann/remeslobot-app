<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Čekající karty schválení odloženého příkazu. Jediný dotaz pravidla „na totéž čeká nejvýš jedna karta příkazu“ pro
 * nástroje Báry (`CommandCards`) i pro příkaz, který kartu zakládá sám (sleva do nabídky, #1537).
 */
final class PendingApprovals
{
    /**
     * Čekající karty příkazu `$command` na subjektu `$subject`, jejichž vstup má v každém poli `$inputIn` jednu z hodnot,
     * od nejstarší. S `$shared` i karty nad subjekty, které vidí celá firma (nabídka balíku pro účetní, #2538); karta
     * v soukromém rozhovoru jiného člena mezi nimi není. Ve firmě z kontextu.
     *
     * @param  array<string, list<string>>  $inputIn
     * @return Collection<int, Proposal>
     */
    public static function ofCommand(SubjectRef $subject, string $command, array $inputIn, bool $shared = false): Collection
    {
        $query = Proposal::query()
            ->where(fn (Builder $over) => $over->where(fn (Builder $own) => $own->where('subject_type', $subject->type)->where('subject_id', $subject->id))
                ->when($shared, fn (Builder $any) => $any->orWhereNotIn('subject_type', app(ProposalSubjects::class)->ownedBySubjectUser())))
            ->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', $command);
        foreach ($inputIn as $field => $values) {
            $query->whereIn("payload->command->input->{$field}", $values);
        }

        return $query->orderBy('created_at')->get();
    }
}
