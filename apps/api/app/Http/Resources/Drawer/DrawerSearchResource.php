<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Hledání v šuplíku, jak ho vidí ten, kdo se ptal: otázka, přihrádka, jak je na tom, kde Bára
 * zrovna hledá a co odpověděla. Řádek záznamu pod větou má stejný tvar jako řádek výpisu
 * ({@see DrawerRecordRowResource}); je takový, jak ho Bára přečetla, když odpovídala. Uložený
 * řádek stav nenese, když ho druh nemá; aplikace dostane vždy celý tvar řádku.
 *
 * @property DrawerSearch $resource
 */
final class DrawerSearchResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, question: string, section: string|null, state: DrawerSearchState, status_text: string|null, answer: array{sentence: string, records: list<array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status: string|null}>}|null} */
    public function toArray(Request $request): array
    {
        $search = $this->resource;
        $answer = $search->answer;

        return [
            'id' => $search->id,
            'question' => $search->question,
            'section' => $search->section,
            'state' => $search->state,
            'status_text' => $search->status_text,
            'answer' => $answer === null ? null : [
                'sentence' => $answer['sentence'],
                /**
                 * Řádky záznamů pod větou: adresa (`druh/id`), druh, název, podtitul, čas záznamu a stav u druhu, který ho má.
                 *
                 * @var list<array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status: string|null}>
                 */
                'records' => array_map(self::row(...), $answer['records']),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $stored  řádek, jak ho uložila odpověď (`RecordRow::toArray()`)
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status: string|null}
     */
    private static function row(array $stored): array
    {
        /** @var array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string} $stored */
        return [
            'address' => $stored['address'],
            'kind' => $stored['kind'],
            'title' => $stored['title'],
            'subtitle' => $stored['subtitle'],
            'date' => $stored['date'],
            'status' => $stored['status'] ?? null,
        ];
    }
}
