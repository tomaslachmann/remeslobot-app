<?php

namespace App\Domain\Drawer\Records\Jobs\Sentences\WaitingOnCustomer;

use App\Domain\Drawer\Records\Jobs\JobFacts;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentence;
use App\Domain\Jobs\JobStatus;

/**
 * „Čeká na Novákovou“ (návrh 11c, „Čeká na ni“): zakázka je nabídnutá a rozhodnutí je na
 * zákazníkovi. Jméno ve 4. pádě má aplikace z tvarů jména zákazníka v řádku (`name_forms`).
 *
 * TODO(#1295): nabídka se zatím pozná jen ze stavu zakázky; věta má platit podle odeslané verze nabídky
 * (`quotes`, `quote_revisions.sent_at`).
 */
final readonly class WaitingOnCustomerSentence implements JobSentence
{
    public const string NAME = 'waiting_on_customer';

    public function name(): string
    {
        return self::NAME;
    }

    public function applies(JobFacts $facts): bool
    {
        return $facts->status === JobStatus::Quoted;
    }
}
