<?php

namespace App\Domain\Assistant\Tools\ProposeRoomAssignment;

use App\Domain\Proposals\Commands\AssignRoom\AssignRoomCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use Illuminate\Database\Eloquent\Builder;

/**
 * Karty návrhu přiřazení (`assign_room`) u místnosti: jedno místo pro nástroj, který druhou kartu nezaloží, dokud
 * první čeká ({@see ProposeRoomAssignmentTool}), i pro stažení po ručním přiřazení ({@see WithdrawAssignedRoomCards}).
 * Čte ve firmě z kontextu.
 */
final class AssignmentCards
{
    /**
     * @param  list<ProposalStatus>  $statuses
     * @return Builder<Proposal>
     */
    public static function of(SubjectRef $subject, array $statuses): Builder
    {
        return Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('type', ApprovalType::NAME)->whereIn('status', $statuses)
            ->where('payload->command->type', AssignRoomCommand::NAME);
    }
}
