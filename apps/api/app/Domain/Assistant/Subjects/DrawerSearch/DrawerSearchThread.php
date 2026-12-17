<?php

namespace App\Domain\Assistant\Subjects\DrawerSearch;

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;
use Throwable;

/**
 * Vlákno hledání v šuplíku (#1718): doplňující otázka v liště naváže na předchozí otázky téhož člověka, dokud jsou v okně.
 * Server žádné „sezení lišty“ nezná, vlákno je okno nad řádky `drawer_searches` a nad pamětí nástrojů. Obě berou tutéž
 * zásadu ({@see policy()}: počet a stáří), ale počítají po svém: historie bere posledních {@see ToolMemoryPolicy::$turns}
 * dokončených nezrušených hledání, paměť posledních {@see ToolMemoryPolicy::$turns} tahů bez ohledu na stav, takže
 * s neúspěšným hledáním mezi nimi sahá historie o kus dál. Začátek okna dává {@see ToolMemory::replayStart()}.
 * Zda nová otázka navazuje, posoudí model, kód text nečte (ADR 0041). Čte v `UserContext` tazatele a ve firmě volajícího.
 *
 * Částky z dřívějších odpovědí se nepřehrávají (zakladatel 1. 12. 2026: částku smí Bára říct jen z výsledku nástroje
 * v tomto tahu, #1717): odpověď, která nesla součet nebo záznam s mírou, jde do historie bez věty a s údajem, že měla
 * částku ({@see history()}).
 */
final class DrawerSearchThread
{
    /** Klíč historie v popisu hledání ({@see DrawerSearchTurnSubject::describe()}); u první otázky chybí. */
    public const string KEY = 'history';

    /**
     * Jestli tah navazuje na dřívější odpověď ve vlákně (#1734): rozhovor `$prompt`, jak ho tah dostal, nese v popisu
     * hledání historii. Pozná ji podle klíče v JSON popisu, text otázek ani vět se nečte; klíč uvnitř otázky je
     * escapovaný, takže ho nenapodobí.
     */
    public static function in(Prompt $prompt): bool
    {
        return str_contains($prompt->system, '"'.self::KEY.'": [');
    }

    /** Strop znaků bloku a jednoho výsledku jako u rozhovoru: hledání čte stejné nástroje (#1715). */
    public static function policy(): ToolMemoryPolicy
    {
        return new ToolMemoryPolicy(turns: 4, maxAgeHours: 4, totalChars: 20000, resultChars: 14000);
    }

    /**
     * Dřívější dokončená hledání před hledáním `$currentId` od nejstaršího: otázka a dřívější odpověď. Zrušená a
     * neúspěšná hledání se nepočítají, odpověď „zkus to jinak“ nic nesděluje.
     *
     * Dřívější odpověď, která nesla částku, věta nejde: uložená je jen hotová věta s dosazenou částkou, ne zástupná místa.
     * Nesla ji, když tah, který odpověď podal, sečetl peníze přes `get_total` (krok tahu), nebo je pod větou záznam druhu
     * s mírou (strukturovaná data řádku, text věty se nečte). Pak je u hledání jen `earlier_answer_had_amount`, a
     * částku si Bára přečte znovu nástrojem.
     *
     * Kontrola věty hledání běží u každého navazujícího hledání (#1734, {@see in()}), takže zopakovanou částku zastaví
     * i bez toho; částka z historie přesto nevychází (zakladatel 1. 12. 2026, výše).
     *
     * TODO(#296): „zapomeň“ maže jen paměť nástrojů; otázky a věty v `drawer_searches` zůstávají v okně, jako historie
     * rozhovoru řemeslníka. Výmaz člověka je má redigovat.
     *
     * @return list<array{asked_at: string, section?: string, question: string, earlier_answer?: string, earlier_answer_had_amount?: bool}>
     */
    public static function history(AssistantTurn $turn, string $currentId): array
    {
        $searches = DrawerSearch::query()
            ->where('user_id', $turn->subjectId)
            ->where('state', DrawerSearchState::Done)
            ->whereNull('cancelled_at')
            ->whereRaw('(created_at, id) < (select created_at, id from drawer_searches where id = ?)', [$currentId])
            ->where('created_at', '>=', app(ToolMemory::class)->replayStart($turn) ?? $turn->startedAt)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::policy()->turns)
            ->get()->reverse();
        $summed = TurnStepRecord::query()->whereIn('turn_id', $searches->pluck('turn_id')->filter()->all())
            ->where('kind', TurnStepKind::ToolResult)->where('tool_name', GetTotalTool::NAME)->where('is_error', false)
            ->pluck('turn_id')->all();

        return array_values($searches->map(fn (DrawerSearch $search) => [
            'asked_at' => $search->created_at->format(DATE_ATOM),
            ...($search->section === null ? [] : ['section' => $search->section]),
            'question' => $search->question,
            ...(in_array($search->turn_id, $summed, true) || self::measured($search)
                ? ['earlier_answer_had_amount' => true]
                : ['earlier_answer' => $search->answer['sentence'] ?? '']),
        ])->all());
    }

    /**
     * Je pod odpovědí záznam druhu s penězi ({@see RecordKinds::carriesMoney()}, stejná definice jako kontrola po čtení,
     * #850)? Druh, který registr nezná, se bere jako s penězi.
     */
    private static function measured(DrawerSearch $search): bool
    {
        $kinds = app(RecordKinds::class);
        foreach ($search->answer['records'] ?? [] as $record) {
            $kind = is_string($record['kind'] ?? null) ? $record['kind'] : '';
            try {
                if ($kinds->find($kind) === null || $kinds->carriesMoney($kind)) {
                    return true;
                }
            } catch (Throwable) {
                return true;
            }
        }

        return false;
    }
}
