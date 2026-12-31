<?php

namespace App\Domain\Push;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RaisedOutsideTurnType;
use App\Domain\Rules\Authorization\Inform;

/**
 * O kterém návrhu přijde řemeslníkovi oznámení na telefon: jediná definice pro otevření okna i pro souhrn. Karta z jeho
 * vlastního rozhovoru s Bárou se neoznamuje, protože je právě v aplikaci (rozhodnutí orchestrátora 17. 11. 2026); karta,
 * kterou do rozhovoru přinesl kód mimo tah ({@see RaisedOutsideTurnType}), ano, jinak by se o ní nedozvěděl (#238).
 * Na telefon jde jen návrh, o kterém má řemeslník vědět nahlas ({@see Proposal::$inform}).
 */
final readonly class PushedProposals
{
    public function __construct(private ProposalSubjects $subjects, private ProposalTypes $types) {}

    public function includes(Proposal $proposal): bool
    {
        if ($proposal->inform !== Inform::Alert) {
            return false;
        }
        if (! in_array($proposal->subject_type, $this->subjects->ownedBySubjectUser(), true)) {
            return true;
        }
        $type = $this->types->find($proposal->type);

        return $type instanceof RaisedOutsideTurnType && $type->raisedOutsideTurn($proposal);
    }
}
