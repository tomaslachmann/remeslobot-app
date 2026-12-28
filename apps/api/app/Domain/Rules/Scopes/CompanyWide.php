<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Actions\Targets\EntityRef;

/** Typ rozsahu, do kterého patří všechno ve firmě: jeho dohoda platí pro každý cíl, i pro úkon bez entity. */
interface CompanyWide
{
    /** Rozsah firmy z kontextu. */
    public function everything(): EntityRef;
}
