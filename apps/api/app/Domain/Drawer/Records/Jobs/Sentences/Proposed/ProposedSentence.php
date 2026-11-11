<?php

namespace App\Domain\Drawer\Records\Jobs\Sentences\Proposed;

use App\Domain\Appointments\Side;
use App\Domain\Drawer\Records\Jobs\JobFacts;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentence;

/**
 * „Navrženo“ (návrh 11c, „Obhlídka kuchyně · út 3. 11. v 9:00“): zákazník dostal čas termínu
 * a ještě ho nepotvrdil (nabídnutý čas nebo přesun od řemeslníka).
 */
final readonly class ProposedSentence implements JobSentence
{
    public const string NAME = 'proposed';

    public function name(): string
    {
        return self::NAME;
    }

    public function applies(JobFacts $facts): bool
    {
        return $facts->awaits(Side::Customer);
    }
}
