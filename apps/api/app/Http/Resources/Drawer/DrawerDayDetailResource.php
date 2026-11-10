<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Company\Company;
use App\Domain\Drawer\Sections\Days\DayDetail;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Http\Resources\Conversation\FoldedDayResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detail dne: řádek dne (`day`), zastávky řemeslníka (`stops`, stejné řádky jako návštěvy ve výpisu
 * záznamů) a kroky parťáka (`steps`), obojí od nejstaršího. Aplikace je skládá do osy podle času
 * (`stops[].date`, `steps[].at`) a zastávky od kroků odlišuje.
 *
 * @property DayDetail $resource
 */
final class DrawerDayDetailResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{day: FoldedDayResource, stops: AnonymousResourceCollection<int, DrawerRecordRowResource>, steps: list<array{id: string, kind: StepKind, at: string}>} */
    public function toArray(Request $request): array
    {
        $detail = $this->resource;
        $timezone = Company::current()->timezone->name;

        return [
            'day' => new FoldedDayResource($detail->day),
            'stops' => DrawerRecordRowResource::collection(array_map(fn ($stop) => $stop->toArray(), $detail->stops)),
            /**
             * Kroky parťáka z deníku: `kind` je `did` (udělal), `proposed` (navrhl) nebo `discarded` (zahodil), `at` čas zápisu v pásmu firmy (ISO 8601). Co přesně krok byl, deník říká až v přihrádce Co udělala Bára.
             *
             * @var list<array{id: string, kind: StepKind, at: string}>
             */
            'steps' => array_map(fn (AssistantStep $step) => [
                'id' => $step->id,
                'kind' => $step->kind,
                'at' => $step->created_at->setTimezone($timezone)->toIso8601String(),
            ], $detail->steps),
        ];
    }
}
