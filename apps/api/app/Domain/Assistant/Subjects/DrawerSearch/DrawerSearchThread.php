<?php

namespace App\Domain\Assistant\Subjects\DrawerSearch;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ToolMemory\RemembersToolResults;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;

/**
 * Vlákno hledání v šuplíku (#1718): doplňující otázka v liště naváže na předchozí otázky téhož člověka, dokud jsou v okně.
 * Server žádné „sezení lišty“ nezná, vlákno je okno: posledních {@see ToolMemoryPolicy::$turns} dokončených hledání, od času, od kterého se
 * přehrává paměť ({@see ToolMemory::replayStart()}, nejvýš {@see ToolMemoryPolicy::$maxAgeHours} hodin). Okno dává jediná zásada ({@see policy()}) a platí pro
 * historii otázek a odpovědí tady i pro paměť nástrojů režimu ({@see RemembersToolResults}).
 * Zda nová otázka navazuje, posoudí model, kód text nečte (ADR 0041). Čte v `UserContext` tazatele a ve firmě volajícího.
 */
final class DrawerSearchThread
{
    /** Strop znaků bloku a jednoho výsledku jako u rozhovoru: hledání čte stejné nástroje (#1715). */
    public static function policy(): ToolMemoryPolicy
    {
        return new ToolMemoryPolicy(turns: 4, maxAgeHours: 4, totalChars: 20000, resultChars: 14000);
    }

    /**
     * Dřívější dokončená hledání před hledáním `$currentId` od nejstaršího: otázka a věta odpovědi. Zrušená a neúspěšná
     * hledání se nepočítají, odpověď „zkus to jinak“ nic nesděluje.
     *
     * @return list<array{asked_at: string, section?: string, question: string, answer: string}>
     */
    public static function history(AssistantTurn $turn, string $currentId): array
    {
        $policy = self::policy();
        $searches = DrawerSearch::query()
            ->where('user_id', $turn->subjectId)
            ->where('state', DrawerSearchState::Done)
            ->whereNull('cancelled_at')
            ->whereRaw('(created_at, id) < (select created_at, id from drawer_searches where id = ?)', [$currentId])
            ->where('created_at', '>=', app(ToolMemory::class)->replayStart($turn) ?? $turn->startedAt)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($policy->turns)
            ->get()->reverse();

        return array_values($searches->map(fn (DrawerSearch $search) => [
            'asked_at' => $search->created_at->format(DATE_ATOM),
            ...($search->section === null ? [] : ['section' => $search->section]),
            'question' => $search->question,
            'answer' => $search->answer['sentence'] ?? '',
        ])->all());
    }
}
