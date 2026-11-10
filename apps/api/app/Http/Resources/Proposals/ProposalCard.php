<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Jobs\Job;
use App\Domain\Proposals\OpenProposal;

/**
 * Karta návrhu ve výpisu pro aplikaci: čekající návrh a zakázky, jejichž místo realizace karta
 * řemeslníkovi ukáže (#867). Která to jsou, skládá {@see ProposalCards}.
 */
final readonly class ProposalCard
{
    /** @param  list<Job>  $jobSites  jen zakázky s místem realizace */
    public function __construct(public OpenProposal $open, public array $jobSites) {}
}
