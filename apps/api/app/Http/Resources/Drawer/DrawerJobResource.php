<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Celá zakázka ze šuplíku, jak ji přečetl druh záznamu ({@see JobsRecordKind::read()}); tady má
 * jen tvar pro kontrakt.
 *
 * TODO(#292): doklady zakázky (nabídka, faktura) a kroky z nich, až budou doklady uložené.
 * TODO(#293): peníze zakázky (nabídnuto, zaplaceno), až budou platby.
 * TODO(#285): co si Bára k zakázce pamatuje, až bude vybavování (série #900 až #903); čtení je v druhu `memories`.
 *
 * @property array{address: string, title: string, status: string, close_reason: string|null, close_note: string|null, job_site_address: string|null, created_at: string|null, room_id: string|null, customer: array{address: string, name: string|null}, contacts: list<array{address: string, name: string|null, note: string|null}>, visits_count: int, visits: list<array{address: string, starts_at: string, ends_at: string}>} $resource
 */
final class DrawerJobResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, title: string, status: string, close_reason: string|null, close_note: string|null, job_site_address: string|null, created_at: string|null, room_id: string|null, customer: array{address: string, name: string|null}, contacts: list<array{address: string, name: string|null, note: string|null}>, visits_count: int, visits: list<array{address: string, starts_at: string, ends_at: string}>} */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
