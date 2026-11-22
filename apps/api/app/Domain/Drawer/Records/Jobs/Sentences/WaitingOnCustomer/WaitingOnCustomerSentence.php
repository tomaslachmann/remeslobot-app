<?php

namespace App\Domain\Drawer\Records\Jobs\Sentences\WaitingOnCustomer;

use App\Domain\Drawer\Records\Jobs\JobFacts;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentence;

/**
 * „Čeká na Novákovou“ (návrh 11c, „Čeká na ni“): na zákazníkovi je rozhodnutí o nabídce. Platí podle
 * odeslané verze nabídky ve stavu `sent`, i u domluvené zakázky s víceprací; zakázka bez nabídky platí podle
 * stavu nabídnuto ({@see JobFacts::$quotedAt}, rozhodnutí orchestrátora 21. 11. 2026 „2A“, #1295). Jméno
 * ve 4. pádě má aplikace z tvarů jména zákazníka v řádku (`name_forms`).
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
        return $facts->quotedAt !== null;
    }
}
