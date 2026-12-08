<?php

namespace App\Domain\Jobs\CustomerChange;

use Illuminate\Support\Facades\DB;

/** Platný odkaz do portálu vede původnímu zákazníkovi; zrušený (`revoked_at`) nic neblokuje. */
final class ActivePortalLinkBlocker implements CustomerChangeBlocker
{
    public function code(): string
    {
        return 'portal_link_active';
    }

    public function blocks(string $jobId): bool
    {
        return DB::table('portal_links')->where('job_id', $jobId)->whereNull('revoked_at')->exists();
    }
}
