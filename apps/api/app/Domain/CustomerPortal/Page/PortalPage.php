<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Company\Company;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;

/**
 * Co stránka portálu ukáže (ADR 0047): jméno řemeslníka jako na výloze a název zakázky odkazu.
 * Zakázka i firma se berou jen z odkazu, nikdy ze vstupu, a čtou se pod RLS firmy odkazu.
 */
final readonly class PortalPage
{
    public function __construct(public string $tradesmanName, public string $jobTitle) {}

    /** Stránka platného odkazu, nebo `null`, když zakázka nebo firma mezitím zmizela. */
    public static function of(PortalLink $link): ?self
    {
        return CompanyContext::run($link->company_id, function () use ($link): ?self {
            $job = Job::query()->find($link->job_id);
            $company = Company::query()->find($link->company_id);

            return $job === null || $company === null ? null : new self(PublicStorefront::of($company)->name, $job->title);
        });
    }
}
