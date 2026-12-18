<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\Notebook\Notebook;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Přihrádka Zápisník (#1584) tak, jak ji přečetl {@see Notebook::overview()}: seznamy s věcmi.
 *
 * @property array{lists: list<array{name: string, open_count: int, done_count: int, entries: list<array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int}>}>} $resource
 */
final class DrawerNotebookResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{lists: list<array{name: string, open_count: int, done_count: int, entries: list<array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int}>}>} */
    public function toArray(Request $request): array
    {
        // Tvar pole bere kontrakt z inline `@var`.
        return [
            /** @var list<array{name: string, open_count: int, done_count: int, entries: list<array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int}>}> */
            'lists' => $this->resource['lists'],
        ];
    }
}
