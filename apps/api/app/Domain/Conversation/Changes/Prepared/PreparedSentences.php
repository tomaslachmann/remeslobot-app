<?php

namespace App\Domain\Conversation\Changes\Prepared;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Actions\ReserveChangeSentence;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;

/**
 * Věty o změnách připravené předem (#461) pro rozhovor uživatele z kontextu: čtení věty, která
 * odpovídá aktuálním změnám, rezervace pokusu pod denním stropem a uložení nové. Zastaralou
 * (jiný otisk změn) nevrátí nikdy. Píše systém firmy z kontextu.
 */
final readonly class PreparedSentences
{
    public function __construct(private Actions $actions) {}

    /** Věta složená nad týmiž změnami, jak je řemeslník uvidí dne `$today`, nebo `null`. */
    public function matching(ChangesSince $changes, LocalDate $today): ?string
    {
        $kept = PreparedSentence::query()->where('user_id', UserContext::active())->first();

        return $kept?->fingerprint !== null && hash_equals($kept->fingerprint, $changes->fingerprint($today)) ? $kept->sentence : null;
    }

    /** Zarezervuje pokus o větu v den firmy `$today`; `false` nad denním stropem `$limit`. */
    public function reserve(LocalDate $today, int $limit): bool
    {
        return $this->run(new ReserveChangeSentence(UserContext::active(), (string) $today, $limit))->ok();
    }

    /**
     * Uloží větu složenou nad `$changes`, jak je řemeslník uvidí dne `$today`. `$erasuresBefore` je počet výmazů firmy před
     * čtením podkladu: po dalším výmazu se věta odmítne.
     */
    public function keep(ChangesSince $changes, LocalDate $today, string $sentence, int $erasuresBefore): Result
    {
        return $this->run(new KeepChangeSentence(UserContext::active(), $changes->fingerprint($today), $sentence, $erasuresBefore));
    }

    private function run(ReserveChangeSentence|KeepChangeSentence $action): Result
    {
        return $this->actions->run(Actor::system(CompanyContext::active()), $action);
    }
}
