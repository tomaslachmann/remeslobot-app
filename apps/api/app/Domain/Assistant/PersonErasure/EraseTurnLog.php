<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Ai\Calls\ModelCallErasure;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Smazání deníku parťáka po výmazu člověka (#298, díl 1; ADR 0040), zařazené konzumentem {@see ErasedPersonLog}:
 *
 * - tahy nad subjekty člověka a všech, kteří se do něj sloučili (jeho místnosti a zakázky; které to jsou, říká subjekt návrhu
 *   {@see SubjectsOfPersons}, stejná definice jako u výmazu návrhů, a druhy mají v obou registrech stejné jméno), se
 *   smažou i s kroky a pamětí nástrojů; tahy ostatních subjektů (rozhovor řemeslníka, firma) zůstanou jako kostra,
 * - u zakázky, která mezitím přešla na jiného zákazníka, se smažou tahy z doby, kdy byla vymazaného ({@see JobTenures}, #1570),
 * - záznamy volání modelu ({@see ModelCallErasure}) a paměť nástrojů ({@see ToolMemoryErasure}) se smažou za celou
 *   firmu: nesou text bez vazby na člověka, takže je podle něj najít nejde. Zůstanou jen záznamy volání, ze kterých
 *   čte cizí tah, který právě běží (tah jiného zákazníka, řemeslníka): bez nich by skončil zálohou. Vyprší retencí.
 *
 * Běží po potvrzení výmazu, takže nedrží zámek člověka. Každé smazání jde zopakovat, proto se job po pádu nebo výjimce
 * pustí znovu a nic nerozbije; nový tah nad místností vymazaného mezitím nevznikne (stráž subjektu místnosti).
 */
final class EraseTurnLog implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $personId)
    {
        $this->onQueue('assistant');
    }

    public function handle(ProposalSubjects $subjects, TurnLogErasure $turns, ModelCallErasure $modelCalls, ToolMemoryErasure $toolMemory, JobTenures $tenures): void
    {
        CompanyContext::run($this->companyId, function () use ($subjects, $turns, $tenures): void {
            $personIds = [$this->personId, ...PersonMerge::mergedInto($this->personId)];
            $former = $tenures->formerOfPersons($personIds);
            foreach ($subjects->all() as $subject) {
                if (! $subject instanceof SubjectsOfPersons) {
                    continue;
                }
                $turns->subjects($this->companyId, $subject->name(), $subject->idsOfPersons($personIds));
                // ID zakázky má jen tah nad zakázkou, takže se podle druhu subjektu nevětví.
                foreach ($former as $tenure) {
                    $turns->subjects($this->companyId, $subject->name(), $tenure->jobIds, $tenure->period);
                }
            }
        });
        $modelCalls->company($this->companyId, $turns->readByRunningTurn(...));
        $toolMemory->company($this->companyId);
    }
}
