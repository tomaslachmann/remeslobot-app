<?php

namespace App\Domain\Drawer\Sections\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Sections\Section;
use LogicException;

/**
 * Přihrádka Zakázky (vize 5.7): rozdělané a hotové zakázky. Obsah čte aplikace z druhu záznamu
 * `jobs` (#912); na dlaždici je počet rozdělaných (zakladatel 10. 11. 2026: „Počet rozdělaných“).
 */
final readonly class JobsSection implements Section
{
    public function __construct(private RecordKinds $kinds) {}

    public function name(): string
    {
        return 'jobs';
    }

    /** Počítá registr druhů, takže platí totéž co pro výpis: firma aktéra i pevná hranice druhu. */
    public function count(Actor $actor): int
    {
        try {
            return $this->kinds->list($this->kinds->query(JobsRecordKind::NAME, [JobsRecordKind::STATE => JobsRecordKind::OPEN], limit: 1), $actor)->count;
        } catch (Rejection $rejection) {
            // Druh i filtr jsou z kódu, ne ze vstupu: odmítnutí tu je chyba, ne odpověď řemeslníkovi.
            throw new LogicException('Přihrádka Zakázky nespočítala rozdělané zakázky: '.$rejection->getMessage(), previous: $rejection);
        }
    }
}
