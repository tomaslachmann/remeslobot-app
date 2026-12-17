<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Commands\IssuesDocument;
use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, jehož vyřízení může vystavit doklad (u schválení odložený příkaz {@see IssuesDocument}, #1508).
 */
interface IssuesDocumentType extends ProposalType
{
    /** Doklad, který vyřízený návrh `$proposal` opravdu vystavil (provedení prošlo); jinak `null`, i u neprovedeného. */
    public function issuedDocument(Proposal $proposal): ?string;
}
