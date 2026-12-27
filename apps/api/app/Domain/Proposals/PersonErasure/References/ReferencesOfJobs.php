<?php

namespace App\Domain\Proposals\PersonErasure\References;

use App\Domain\Proposals\PersonErasure\ProposalsErasureStep;

/**
 * Věc zakázky, která se zakázkou přechází na jiného zákazníka (koncept nabídky nebo faktury). Karta, která na ni odkazuje, pak
 * může být z doby vymazaného, i když věc už patří jinému (#1570); čí karta je, rozhodne {@see ProposalsErasureStep} podle
 * toho, kdy vznikla.
 */
interface ReferencesOfJobs extends CardReference
{
    /**
     * ID věcí tohoto druhu u zakázek `$jobIds` ve firmě z kontextu.
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    public function idsOfJobs(array $jobIds): array;
}
