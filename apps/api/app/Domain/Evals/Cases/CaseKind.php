<?php

namespace App\Domain\Evals\Cases;

use App\Domain\Evals\EvalsServiceProvider;
use App\Support\Registry\Named;
use InvalidArgumentException;

/**
 * Druh eval případu (klíč `kind` v YAML): modul v podsložce `Kinds/<Druh>` registrovaný pod
 * {@see EvalsServiceProvider::KINDS}. Druh přečte a ověří svůj případ a ví, jak ho pustit;
 * spouštěč sady se podle druhu nevětví.
 */
interface CaseKind extends Named
{
    /**
     * @throws InvalidArgumentException když případ nemá tvar druhu
     */
    public function parse(CaseFile $file): EvalCase;
}
