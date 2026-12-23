<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\StepLog\Silence\SilentDaysPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dny, kdy Bára zvažovala, pro přihrádku Co udělala Bára (#197): mlčení složené za den. Slova („zvažovala 6×,
 * mlčela 4×“, důvod mlčení) skládá aplikace ze stálých hodnot.
 *
 * @property SilentDaysPage $resource
 */
final class DrawerSilentDaysResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{items: list<array{date: string, considered: int, silent: int, decisions: list<DrawerSilentDecisionResource>}>, next_cursor: string|null} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;

        return [
            /**
             * Dny firmy se zvažováním od nejnovějšího. `date` je den, kdy Bára rozhodla (jako `today` šuplíku),
             * `considered` kolikrát ten den zvažovala (počet rozhodnutí myslících tahů) a `silent` kolikrát z toho
             * mlčela nebo si věc odložila. `decisions` jsou právě tahle rozhodnutí (`silent` a `revisit`) od nejnovějšího.
             *
             * @var list<array{date: string, considered: int, silent: int, decisions: list<DrawerSilentDecisionResource>}>
             */
            'items' => array_map(fn (array $day) => [
                'date' => $day['date'],
                'considered' => $day['considered'],
                'silent' => $day['silent'],
                'decisions' => array_map(fn (array $decision) => new DrawerSilentDecisionResource(['decision' => $decision, 'room' => $page->rooms[$decision['id']] ?? null]), $day['decisions']),
            ], $page->days),
            /** Den, před kterým výpis pokračuje (`cursor` další stránky); `null` = poslední stránka. */
            'next_cursor' => $page->nextCursor,
        ];
    }
}
