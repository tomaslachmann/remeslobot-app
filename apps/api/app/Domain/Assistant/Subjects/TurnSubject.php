<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Support\Registry\Named;

/**
 * Subjekt tahu (místnost, později rozhovor s řemeslníkem): nad ním je zámek, fronta a dávkování
 * vstupů (návrh §1.3). Modul v podsložce `Subjects/<Subjekt>` registrovaný pod
 * {@see AssistantServiceProvider::SUBJECTS}; jméno je v `assistant_turns.subject_type`. Jádro
 * tahu se podle subjektu nevětví. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
interface TurnSubject extends Named
{
    /**
     * Vstupy subjektu ze zdrojů `$sources` (kanály, které režim tahu zpracovává) po `$afterId`
     * (výlučně, `null` = od začátku) až po `$untilId` (včetně, `null` = do konce), v pořadí
     * subjektu. Prázdné, když subjekt neexistuje.
     *
     * @param  bool  $resume  obnovení již založeného tahu zachová jeho původní vstupy
     * @param  list<string>  $sources
     */
    public function inputs(string $subjectId, array $sources, ?string $afterId, ?string $untilId = null, bool $resume = false): TurnInputs;

    /**
     * Vrstva 5 kontextu (návrh §1.2): kdo je subjekt, jeho zakázky, paměť podle režimu a historie
     * před vstupy tahu. Obsah od zákazníků jen jako data se zdrojem.
     */
    public function describe(AssistantTurn $turn, TurnInputs $inputs): string|SubjectDescription;

    /**
     * Změnilo se od založení tahu `$turn`, z čeho tah vycházel (vrácené přiřazení místnosti, #692)?
     * Tah pak skončí bez odpovědi a bez předání.
     */
    public function overtaken(AssistantTurn $turn): bool;

    /** Subjekt návrhu (registr návrhů), do kterého jde otázka řemeslníkovi z tahu. */
    public function proposalSubject(): string;
}
