<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Jobs\JobStatus;
use App\Http\OpenApi\Names\Registries\JobSentenceName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Celá zakázka ze šuplíku, jak ji přečetl druh záznamu ({@see JobsRecordKind::read()}), a k ní
 * místnost zákazníka (`room_id`), kterou dostává jen aplikace.
 *
 * TODO(#292): doklady zakázky (nabídka, faktura) a kroky z nich, až budou doklady uložené.
 * TODO(#293): peníze zakázky (nabídnuto, zaplaceno), až budou platby.
 *
 * Co si Bára k zakázce pamatuje, detail nenese: aplikace to čte výpisem druhu `memories`
 * s `filters[job_id]`, stejnou cestou a se stejnou hranicí paměti jako Šuplík i Bára.
 *
 * @property array{address: string, title: string, status: string, close_reason: string|null, close_note: string|null, job_site_address: string|null, created_at: string|null, customer: array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null}, sentence: string|null, progress: array{day: int, days: int, next_at: string|null}|null, quoted_at: string|null, muted: bool, contacts: list<array{address: string, name: string|null, note: string|null}>, visits_count: int, visits: list<array{address: string, starts_at: string, ends_at: string}>, room_id: string|null} $resource
 */
final class DrawerJobResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, title: string, status: string, close_reason: string|null, close_note: string|null, job_site_address: string|null, created_at: string|null, customer: array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null}, sentence: string|null, progress: array{day: int, days: int, next_at: string|null}|null, quoted_at: string|null, muted: bool, contacts: list<array{address: string, name: string|null, note: string|null}>, visits_count: int, visits: list<array{address: string, starts_at: string, ends_at: string}>, room_id: string|null} */
    public function toArray(Request $request): array
    {
        $job = $this->resource;

        // Tvar pole bere kontrakt z inline `@var`: čtení druhu je pro něj jen pole bez typů.
        return [
            /** @var string */
            'address' => $job['address'],
            /** @var string */
            'title' => $job['title'],
            /** @var JobStatus */
            'status' => $job['status'],
            /** @var string|null */
            'close_reason' => $job['close_reason'],
            /** @var string|null */
            'close_note' => $job['close_note'],
            /** @var string|null */
            'job_site_address' => $job['job_site_address'],
            /** @var string|null */
            'created_at' => $job['created_at'],
            /** @var array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null} */
            'customer' => $job['customer'],
            /**
             * Věta stavu do hlavičky, stejná jako v řádku výpisu; `null` u uzavřené zakázky a tam,
             * kde žádná věta neplatí.
             *
             * @var JobSentenceName|null
             */
            'sentence' => $job['sentence'],
            /**
             * Průběh ze všech domluvených termínů zakázky, stejný jako v řádku výpisu: `day`
             * kolikátý den už začal, `days` z kolika, `next_at` kdy se pokračuje; `null` bez
             * domluveného termínu a u uzavřené zakázky.
             *
             * @var array{day: int, days: int, next_at: string|null}|null
             */
            'progress' => $job['progress'],
            /**
             * Kdy zakázce odešla nabídka, na kterou čeká zákazník (u zakázky bez nabídky ve stavu nabídnuto
             * kdy do něj přešla); `null`, když na zákazníka nic nečeká, i u uzavřené zakázky.
             *
             * @var string|null
             */
            'quoted_at' => $job['quoted_at'],
            /**
             * Nabídka, na kterou zákazník 14 dní nenapsal.
             *
             * @var bool
             */
            'muted' => $job['muted'],
            /** @var list<array{address: string, name: string|null, note: string|null}> */
            'contacts' => $job['contacts'],
            /** @var int */
            'visits_count' => $job['visits_count'],
            /** @var list<array{address: string, starts_at: string, ends_at: string}> */
            'visits' => $job['visits'],
            /** @var string|null */
            'room_id' => $job['room_id'],
        ];
    }
}
