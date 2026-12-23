<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Ai\Calls\ModelCallErasure;
use App\Domain\Assistant\Subjects\PersonSubjects;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro deník parťáka (#298, díl 1; ADR 0040):
 *
 * - tahy nad subjekty člověka (jeho místnosti a zakázky, {@see PersonSubjects}) se smažou i s kroky a pamětí nástrojů;
 *   tahy ostatních subjektů (rozhovor řemeslníka, firma) zůstanou jako kostra bez obsahu,
 * - záznamy volání modelu ({@see ModelCallErasure}) a paměť nástrojů ({@see ToolMemoryErasure}) se smažou za celou
 *   firmu: nesou text bez vazby na člověka, takže je podle něj najít nejde. Zůstanou jen záznamy volání, ze kterých
 *   čte cizí tah, který právě běží (tah jiného zákazníka, řemeslníka): bez nich by skončil zálohou. Vyprší retencí.
 *
 * Vlastní zámky krok nebere: deník není v transakci výmazu, maže ho retenční role jiným spojením a žádný řádek, který
 * výmaz drží, k tomu nepotřebuje. Smazání proto platí hned; když se výmaz potom vrátí (odmítnutí jiného kroku), zůstane
 * deník smazaný a nic dalšího se nezmění. Opakování po takovém pokusu nic nerozbije. Až po potvrzení výmazu mazat
 * nejde: pád mezi potvrzením a smazáním by deník nechal a opakovaný výmaz už vymazaného kroky nevolá.
 */
final readonly class TurnLogErasureStep implements ErasureStep
{
    public function __construct(
        private TurnSubjects $subjects,
        private TurnLogErasure $turns,
        private ModelCallErasure $modelCalls,
        private ToolMemoryErasure $toolMemory,
    ) {}

    public function name(): string
    {
        return 'assistant_log';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $company = $context->companyId();
        foreach ($this->subjects->all() as $subject) {
            if ($subject instanceof PersonSubjects) {
                $this->turns->subjects($company, $subject->name(), $subject->subjectIdsOf($personIds));
            }
        }
        $this->modelCalls->company($company, $this->turns->runningCallIds($company));
        $this->toolMemory->company($company);
    }
}
