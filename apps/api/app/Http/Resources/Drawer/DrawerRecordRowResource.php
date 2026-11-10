<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Memories\MemoryOrigin;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Řádek záznamu šuplíku, stejný pro každý druh i místo, kde ho aplikace dostane (výpis přihrádky,
 * záznamy pod větou hledání): adresa, podle které jde záznam přečíst celý (`druh/id`), to, podle
 * čeho ho člověk pozná, čas záznamu a stav u druhu, jehož záznam stav má (stav zakázky, potvrzení položky ceníku); slovo ke
 * stavu má aplikace. U člověka je `initial`, iniciála od modelu pro avatar (#458), u paměti `origin`,
 * odkud to Bára ví; slovo k němu má aplikace.
 *
 * Bere řádek jako pole z {@see RecordRow::toArray()}: tak ho dává výpis i uložená odpověď hledání.
 * Stav, iniciálu a původ tam nese jen řádek druhu, který je má; aplikace dostane vždy celý tvar.
 *
 * @property array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string} $resource
 */
final class DrawerRecordRowResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status: string|null, initial: string|null, origin: string|null} */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'address' => $row['address'],
            'kind' => $row['kind'],
            'title' => $row['title'],
            /** @var string|null */
            'subtitle' => $row['subtitle'],
            /** @var string|null */
            'date' => $row['date'],
            'status' => $row['status'] ?? null,
            'initial' => $row['initial'] ?? null,
            /** @var MemoryOrigin|null */
            'origin' => $row['origin'] ?? null,
        ];
    }
}
