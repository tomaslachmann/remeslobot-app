<?php

namespace App\Domain\Jobs\CustomerChange;

use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\JobCustomer;

/**
 * Platný odkaz do portálu, který vede dosavadnímu zákazníkovi zakázky. Odkaz kontaktní osoby zůstává
 * platný a změně nevadí; zrušený (`revoked_at`) také ne.
 */
final class ActivePortalLinkBlocker implements CustomerChangeBlocker
{
    public function code(): string
    {
        return 'portal_link_active';
    }

    public function blocks(string $jobId): bool
    {
        return PortalLink::query()
            ->where('job_id', $jobId)
            ->where('person_id', JobCustomer::of($jobId))
            ->whereNull('revoked_at')
            ->exists();
    }
}
