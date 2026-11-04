<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník návrhu pro kroky nad ním, které ho deklarují ({@see ConcernsCustomer}): zákazník
 * subjektu návrhu (místnost, termín, soubor), podle modulu subjektu. Čte ve firmě
 * z `CompanyContext::run()` volajícího; návrh jiné firmy nenajde (404, jako akce sama).
 */
final class ProposalCustomer
{
    /** @throws ModelNotFoundException */
    public static function of(string $proposalId): ?string
    {
        $proposal = AggregateLookup::find(Proposal::class, $proposalId);

        return app(ProposalSubjects::class)->get($proposal->subject_type)->customerId($proposal->subject_id);
    }
}
