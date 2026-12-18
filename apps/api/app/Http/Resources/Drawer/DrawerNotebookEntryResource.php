<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\Notebook\Notebook;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Věc Zápisníku (#1584) tak, jak ji vrací {@see Notebook::entry()}: v přihrádce i po ťuknutí.
 *
 * @property array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int} $resource
 */
final class DrawerNotebookEntryResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int} */
    public function toArray(Request $request): array
    {
        return [
            'entry' => $this->resource['entry'],
            'text' => $this->resource['text'],
            'amount' => $this->resource['amount'],
            /** `open` otevřená, `done` odškrtnutá (zrušené se neukazují). */
            'state' => $this->resource['state'],
            /** `conversation` z rozhovoru, `quote` převzatá z nabídky zakázky. */
            'origin' => $this->resource['origin'],
            'job' => $this->resource['job'],
            'job_title' => $this->resource['job_title'],
            'version' => $this->resource['version'],
        ];
    }
}
