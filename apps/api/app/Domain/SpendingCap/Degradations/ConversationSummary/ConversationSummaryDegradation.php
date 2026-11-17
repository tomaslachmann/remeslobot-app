<?php

namespace App\Domain\SpendingCap\Degradations\ConversationSummary;

use App\Domain\SpendingCap\Degradations\OffFromSoftCap;

/** Shrnutí rozhovoru (#807): nad měkkým stropem nové nevznikne, platí starší shrnutí a záznamy. */
final class ConversationSummaryDegradation extends OffFromSoftCap
{
    public const string NAME = 'conversation_summary';

    public function name(): string
    {
        return self::NAME;
    }
}
