<?php

namespace App\Domain\Files\Subjects;

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Typ vlastníka souboru ověřuje existenci subjektu v aktivní firmě. */
interface FileSubject extends Named
{
    /**
     * Jestli subjekt ve firmě je; zápis souboru k subjektu, který ho mít nesmí, odmítne.
     *
     * @throws Rejection
     */
    public function exists(string $id): bool;

    /** Vazba pro časovou osu zakázky, je-li pro tento subjekt známá. */
    public function jobId(string $id): ?string;

    /**
     * Zákazník, kterého se subjekt týká ({@see ConcernsCustomer}), načtený ve firmě z kontextu;
     * `null` = subjekt zákazníka nemá (firma, místnost bez člověka).
     *
     * @throws ModelNotFoundException subjekt jiné firmy nebo neexistující (404)
     */
    public function customerId(string $id): ?string;
}
