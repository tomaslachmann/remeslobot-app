<?php

namespace App\Domain\Assistant\Thinking;

use Carbon\CarbonImmutable;

/**
 * Proč se Bára ozvala a neozvala (#197; CONTEXT: Podnět, Rozhodnutí, Hlídač): čtení myšlení pro deník.
 * Hlídač není jiný aktér, je to Bára, když přemýšlí sama od sebe; deník tak k jejímu kroku ukáže, co ji
 * k zamyšlení přivedlo a jak se rozhodla, a ke dni, kolikrát zvažovala a mlčela. Jen čte, ve firmě
 * z `CompanyContext::run()` volajícího. Druh podnětu, druh a důvod rozhodnutí jsou stálé hodnoty výčtů
 * myšlení; slova z nich skládá aplikace.
 *
 * @phpstan-type Cue array{kind: string, due_at: CarbonImmutable, event: string|null}
 * @phpstan-type Decision array{id: string, subject_type: string, subject_id: string, kind: string, reason: string, note: string|null, revisit_at: CarbonImmutable|null, decided_at: CarbonImmutable}
 * @phpstan-type Thought array{cues: list<Cue>, decision: Decision|null}
 * @phpstan-type Day array{date: string, considered: int, silent: int, decisions: list<Decision>}
 */
interface ThinkingLog
{
    /**
     * Myšlení tahů `$turnIds`: podněty, které tah vzal (od nejstaršího; `event` je typ události, ze které podnět
     * vznikl, jinak `null`), a jeho rozhodnutí. Tah, který myslící nebyl, ve výsledku chybí.
     *
     * @param  list<string>  $turnIds
     * @return array<string, Thought> podle ID tahu
     */
    public function ofTurns(array $turnIds): array;

    /**
     * Nejvýš `$limit` dnů firmy v pásmu `$timezone`, kdy Bára aspoň jednou zvažovala, před dnem `$before` (bez něj
     * od posledního), od nejnovějšího. `considered` je počet rozhodnutí toho dne, `silent` kolik z nich bylo mlčení
     * nebo „podívám se znovu“, a `decisions` právě tahle od nejnovějšího. Den je den, kdy rozhodla, ne den, na kdy
     * si věc odložila. Den bez zvažování ve výsledku není.
     *
     * @return list<Day>
     */
    public function days(string $timezone, ?string $before, int $limit): array;
}
