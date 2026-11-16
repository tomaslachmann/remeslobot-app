<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Sources\TurnSources;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;

/**
 * Kurzor vstupů subjektu (technický log, ADR 0035): do kterého vstupu už tah odpověděl a kdy
 * tahy přestanou platit jako odpověď. Tahy, které jen navazují na vyřízené vstupy
 * ({@see TurnSources::followingUp()}), kurzor neposouvají.
 */
final readonly class TurnCursor
{
    public function __construct(private TurnSources $sources) {}

    /**
     * Poslední vstup subjektu, který už vzal skončený tah režimu `$mode` (i neúspěšný: ten předal
     * vstupy řemeslníkovi návrhem předání); `null` = žádný. Kurzor je pro každý režim zvlášť:
     * vstupy jiného režimu (jiné kanály) nepřeskočí. Tah, který vstupy ze zpráv nebere (z podnětů,
     * bez `last_input_id`), kurzor zpráv nemá a nepočítá se.
     */
    public function answeredUntil(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId): ?string
    {
        return CompanyContext::run($companyId, fn () => TurnRecord::query()
            ->where(['mode' => $mode, 'subject_type' => $subjectType, 'subject_id' => $subjectId])
            ->where('state', '<>', TurnState::Running)
            ->whereNotIn('trigger', $this->sources->followingUp())
            ->whereNull('reopened_at')
            ->whereNotNull('last_input_id')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first()?->last_input_id);
    }

    /**
     * Tahy režimu `$mode`, které končily na `$inputIds`, přestanou platit jako odpověď: odpověď na
     * vstup neodešla a kurzor se vrátí před ně. Opakování nic nezmění. Vstup, na který už tah
     * navázal, je vyřízený: stažená odpověď z něj původní tah nevrací (#731).
     *
     * @param  list<string>  $inputIds
     */
    public function reopen(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, array $inputIds): void
    {
        CompanyContext::run($companyId, fn () => TurnRecord::on(Connections::LOG)
            ->where(['mode' => $mode, 'subject_type' => $subjectType, 'subject_id' => $subjectId])
            ->whereIn('last_input_id', $inputIds)->whereNull('reopened_at')
            ->whereNotIn('last_input_id', TurnRecord::on(Connections::LOG)->whereIn('trigger', $this->sources->followingUp())->whereIn('last_input_id', $inputIds)->select('last_input_id'))
            ->update(['reopened_at' => now()]), Connections::LOG);
    }
}
