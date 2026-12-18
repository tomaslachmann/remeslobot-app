<?php

namespace App\Domain\Drawer\Sections;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Entry\SectionTile;

/**
 * Přihrádka, jejíž dlaždice nese víc než jeden počet ({@see SectionTile::$figures}, #293). Dlaždici si poskládá sama
 * z jednoho čtení, aby `count` a údaje navíc nikdy nebyly každý z jiné chvíle; jádro šuplíku se nevětví podle jména
 * přihrádky, jen se ptá, jestli ji umí ({@see Section::count()} zůstává pro ostatní).
 */
interface TiledSection extends Section
{
    /** Dlaždice přihrádky pro aktéra, ve firmě z `CompanyContext::run()` volajícího; bez údajů, kdo je číst nesmí. */
    public function tile(Actor $actor): SectionTile;
}
