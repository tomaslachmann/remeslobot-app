<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Hledání v šuplíku, jak ho vidí ten, kdo se ptal: otázka, přihrádka, jak je na tom, kde Bára
 * zrovna hledá a co odpověděla. Řádek záznamu pod větou je řádek výpisu
 * ({@see DrawerRecordRowResource}), takový, jak ho Bára přečetla, když odpovídala.
 *
 * @property DrawerSearch $resource
 */
final class DrawerSearchResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, question: string, section: string|null, state: DrawerSearchState, status_text: string|null, answer: array{sentence: string, records: AnonymousResourceCollection<int, DrawerRecordRowResource>}|null} */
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
                'records' => DrawerRecordRowResource::collection($answer['records']),
            ],
        ];
    }
}
