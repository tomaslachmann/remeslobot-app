<?php

namespace App\Http\Resources\Dictation;

use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Dictation\DictationView;
use App\Http\OpenApi\Json\JsonObject;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stav diktátu po okně nebo po konci. `sentence_kind` je druh věty bloku (`null`, dokud ho model
 * nepoznal), `rows` jsou `row_id` řádků a `slots` sloty druhu věty, které blok už má (slot, který
 * tu není, je prázdný): klíč, stav, hodnota (tvar podle
 * druhu hodnoty, `kind`), u nejasného slotu otázka, u opravy předchozí hodnota a u ztuhlého slotu
 * `segment_id`, po kterém ztuhl. `live`: další okno zpracuje model hned; po 40 oknech nebo 3
 * minutách už ne a blok dokončí finální průchod na konci. `last_seq` je poslední přijaté okno,
 * `outcome` co se stalo s tímto oknem (`null` mimo okno). `questions` jsou otázky po domluvení,
 * dokud diktát běží, prázdné; odpovídá se na ně přes `answers`. `proposal_ids` jsou návrhy ke
 * schválení z hotového bloku (vznikají po konci bez otázek, každá změna jako vlastní návrh,
 * v pořadí řádků bloku; prázdné, když je blok nemá).
 *
 * @property DictationView $resource
 */
final class DictationResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>, live: bool, finished: bool, last_seq: int, outcome: string|null, questions: list<array<string, mixed>>, proposal_ids: list<string>, totals_preview: array<string, mixed>|null} */
    public function toArray(Request $request): array
    {
        $view = $this->resource;

        return [
            'id' => $view->id,
            'sentence_kind' => $view->sentenceKind,
            'rows' => $view->rows,
            /** @var list<array{slot: string, state: 'empty'|'candidate'|'frozen'|'unclear'|'locked', value: JsonObject|null, question: array{slot: string, question: string, options: list<JsonObject>}|null, previous_value: JsonObject|null, frozen_after: string|null}> */
            'slots' => array_map(fn (Slot $slot) => $slot->toArray(), $view->slots),
            'live' => $view->live,
            'finished' => $view->finished,
            'last_seq' => $view->lastSeq,
            'outcome' => $view->outcome?->value,
            /** @var list<array{slots: list<string>, question: string, options: list<JsonObject>, correction: array{segment_id: string, from: int, to: int}|null}> */
            'questions' => $view->questions,
            'proposal_ids' => $view->proposalIds,
            /** @var array{preview: true, complete: bool, unknown_rows: list<string>, price_basis: 'net'|'gross', lines: list<array{row_id: string, amount: int, vat_rate_bp: int, price: array{origin: 'price_list'|'said', amount: int, relation: 'per_unit'|'per_line', list_unit_price?: int}}>, recap: list<array{vat_mode: string, vat_code: string|null, vat_rate_bp: int, base: int, vat: int, total: int}>, base: int, vat: int, total: int, cash_rounding: int, payable: int, notices: list<string>}|null */
            'totals_preview' => $view->totalsPreview?->toArray(),
        ];
    }
}
