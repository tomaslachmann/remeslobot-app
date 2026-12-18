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
        $entry = $this->resource;

        // Tvar pole bere kontrakt z inline `@var`.
        return [
            /** @var string */
            'entry' => $entry['entry'],
            /** @var string */
            'text' => $entry['text'],
            /** @var string|null */
            'amount' => $entry['amount'],
            /**
             * `open` otevřená, `done` odškrtnutá (zrušené se neukazují).
             *
             * @var string
             */
            'state' => $entry['state'],
            /**
             * `conversation` z rozhovoru, `quote` převzatá z nabídky zakázky.
             *
             * @var string
             */
            'origin' => $entry['origin'],
            /** @var string|null */
            'job' => $entry['job'],
            /** @var string|null */
            'job_title' => $entry['job_title'],
            /** @var int */
            'version' => $entry['version'],
        ];
    }
}
