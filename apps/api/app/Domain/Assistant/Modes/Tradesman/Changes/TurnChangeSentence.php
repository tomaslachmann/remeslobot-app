<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Conversation\Changes\Prepared\PreparedSentences;
use App\Domain\Conversation\Changes\Sentences\FromData\DataChangeSentence;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;

/**
 * Věta o změnách z tahu `tradesman` (#461, šev 3 z #220): když se od Minule něco stalo, vrátí
 * větu, kterou tah připravil předem nad týmiž změnami ({@see ChangeSentencePreparation}). Na model
 * se při otevření nečeká: věta z tahu, která ještě není, nebo je zastaralá (jiné změny), se
 * nahradí větou z kódu ({@see DataChangeSentence}) a o novou se požádá na pozadí. Řemeslník tak
 * aplikaci nikdy neotevře bez věty.
 */
final readonly class TurnChangeSentence implements ChangeSentence
{
    public function __construct(
        private PreparedSentences $prepared,
        private DataChangeSentence $fallback,
    ) {}

    public function say(ChangesSince $changes, LocalDate $today): string
    {
        if (! ChangeSentencePreparation::needed($changes)) {
            return $this->fallback->say($changes, $today);
        }
        $sentence = $this->prepared->matching($changes, $today);
        if ($sentence === null) {
            PrepareChangeSentence::request(CompanyContext::active(), UserContext::active());
        }

        return $sentence ?? $this->fallback->say($changes, $today);
    }
}
