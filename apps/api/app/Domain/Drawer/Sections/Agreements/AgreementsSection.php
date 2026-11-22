<?php

namespace App\Domain\Drawer\Sections\Agreements;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Dohody (vize 5.7): na čem se řemeslník s parťákem domluvil. Obsah čte {@see Agreements} (#295);
 * na dlaždici je počet dohod, které teď platí.
 */
final readonly class AgreementsSection implements Section
{
    public function __construct(private Agreements $agreements) {}

    public function name(): string
    {
        return 'agreements';
    }

    public function count(Actor $actor): int
    {
        return $this->agreements->count();
    }
}
