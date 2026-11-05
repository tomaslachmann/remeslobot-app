<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Ai\Prompt;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Support\Time\LocalDate;

/**
 * Podklad věty o změnách (#461) složený v transakci firmy: změny, den firmy, ke kterému patří,
 * a prompt pro model, který se volá až mimo transakci.
 */
final readonly class SentenceDraft
{
    public function __construct(
        public LocalDate $today,
        public ChangesSince $changes,
        public Prompt $prompt,
    ) {}
}
