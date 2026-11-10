<?php

namespace App\Domain\Drawer\Records\Jobs\Sentences\WaitingOnYou;

use App\Domain\Appointments\Side;
use App\Domain\Drawer\Records\Jobs\JobFacts;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentence;

/**
 * „Čeká na tebe“: termín zakázky čeká na potvrzení řemeslníka (podržení od Báry nebo zákazníka,
 * přesun od zákazníka). Řemeslník je na tahu, proto má věta přednost před ostatními.
 */
final readonly class WaitingOnYouSentence implements JobSentence
{
    public const string NAME = 'waiting_on_you';

    public function name(): string
    {
        return self::NAME;
    }

    public function applies(JobFacts $facts): bool
    {
        return $facts->awaits(Side::Tradesman);
    }
}
