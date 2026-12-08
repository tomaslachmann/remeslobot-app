<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;

/** Čekající návrhy a čerstvá oznámení k subjektu ve firmě z kontextu, od nejstaršího, stejný výběr jako {@see Proposals::pending()}. */
final readonly class PendingProposals
{
    public function __construct(private Proposals $proposals, private ProposalSubjects $subjects) {}

    /** @return list<Proposal> */
    public function of(SubjectRef $subject, string $type): array
    {
        return $this->in($subject->type, [$subject->id], $type);
    }

    /**
     * Jako {@see of()}, jen i z míst spojených se subjektem ({@see mergedIds()}): návrh zůstává, kde
     * vznikl, a čte se přes spojení, takže po vrácení přiřazení zase patří své místnosti (#619).
     *
     * @return list<Proposal>
     */
    public function ofMerged(SubjectRef $subject, string $type): array
    {
        return $this->in($subject->type, $this->mergedIds($subject), $type);
    }

    /**
     * ID subjektů, které jsou teď s `$subject` jeden, včetně něj.
     *
     * @return list<string>
     */
    public function mergedIds(SubjectRef $subject): array
    {
        return $this->subjects->get($subject->type)->mergedIds($subject->id);
    }

    /**
     * @param  list<string>  $subjectIds
     * @return list<Proposal>
     */
    private function in(string $subjectType, array $subjectIds, string $type): array
    {
        $proposals = $this->proposals->pending()->where('status', ProposalStatus::Pending)->where('type', $type)
            ->where('subject_type', $subjectType)->whereIn('subject_id', $subjectIds)
            ->orderBy('created_at')->orderBy('id')->get();

        return array_values($proposals->all());
    }
}
