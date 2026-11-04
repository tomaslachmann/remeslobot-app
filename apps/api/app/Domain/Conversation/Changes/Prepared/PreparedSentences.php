<?php

namespace App\Domain\Conversation\Changes\Prepared;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;

/**
 * Věty o změnách připravené předem (#461) pro rozhovor uživatele z kontextu: čtení věty, která
 * odpovídá aktuálním změnám, a uložení nové. Zastaralou (jiný otisk změn) nevrátí nikdy.
 */
final readonly class PreparedSentences
{
    public function __construct(private Actions $actions) {}

    /** Věta složená nad týmiž změnami, jak je řemeslník uvidí dne `$today`, nebo `null`. */
    public function matching(ChangesSince $changes, LocalDate $today): ?string
    {
        $kept = $this->current();

        return $kept !== null && hash_equals($kept->fingerprint, $changes->fingerprint($today)) ? $kept->sentence : null;
    }

    /** Kolik vět pro rozhovor vzniklo v den firmy `$today`. */
    public function preparedOn(LocalDate $today): int
    {
        $kept = $this->current();

        return $kept !== null && $kept->prepared_on === (string) $today ? $kept->prepared_count : 0;
    }

    /** Uloží větu složenou nad `$changes` v den firmy `$today`; píše systém firmy z kontextu. */
    public function keep(ChangesSince $changes, LocalDate $today, string $sentence): Result
    {
        return $this->actions->run(
            Actor::system(CompanyContext::active()),
            new KeepChangeSentence(UserContext::active(), $changes->fingerprint($today), $sentence, (string) $today),
        );
    }

    private function current(): ?PreparedSentence
    {
        return PreparedSentence::query()->where('user_id', UserContext::active())->first();
    }
}
