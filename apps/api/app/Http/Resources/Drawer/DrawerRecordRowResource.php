<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Memories\MemoryOrigin;
use App\Http\OpenApi\Names\Registries\JobSentenceName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Řádek záznamu šuplíku, stejný pro každý druh i místo, kde ho aplikace dostane (výpis přihrádky,
 * záznamy pod větou hledání): adresa, podle které jde záznam přečíst celý (`druh/id`), to, podle
 * čeho ho člověk pozná, čas záznamu a stav u druhu, jehož záznam stav má (stav zakázky, potvrzení položky ceníku); slovo ke
 * stavu má aplikace. U člověka je `initial`, iniciála od modelu pro avatar (#458), u paměti `origin`,
 * odkud to Bára ví; slovo k němu má aplikace. U zakázky je `job` (#949): zákazník pro avatar
 * a větu stavu a věta stavu.
 *
 * Bere řádek jako pole z {@see RecordRow::toArray()}: tak ho dává výpis i uložená odpověď hledání.
 * Stav, iniciálu, původ a údaje zakázky tam nese jen řádek druhu, který je má; aplikace dostane
 * vždy celý tvar. Odpověď hledání uložená před #949 `job` nemá, i u zakázky je pak `null`.
 *
 * @property array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<string, mixed>} $resource
 */
final class DrawerRecordRowResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status: string|null, initial: string|null, origin: string|null, job: array<string, mixed>|null} */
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
            /**
             * Jen u zakázky, u ostatních druhů `null`. `customer` je zákazník: `address` je adresa
             * člověka (stálá barva avataru), `short_name`, `initial` a `name_forms` (pády krátkého
             * jména, „Čeká na Novákovou“ je `accusative`) jsou data od modelu, bez nich `null`.
             * `sentence` je věta stavu: na kom nebo na čem rozdělaná zakázka stojí, slova k ní má
             * aplikace; `null` u uzavřené zakázky a tam, kde žádná věta neplatí (aplikace ukáže
             * slovo stavu).
             *
             * @var array{customer: array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null}, sentence: JobSentenceName|null}|null
             */
            'job' => $row['job'] ?? null,
        ];
    }
}
