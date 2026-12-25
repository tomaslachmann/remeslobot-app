<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Ai\Calls\ModelCallErasure;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Actions\EraseLateWrites;
use App\Domain\People\Events\PersonErased;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Smazání deníku parťáka po výmazu člověka (#298, díl 1; ADR 0040), zařazené konzumentem {@see ErasedPersonLog}:
 *
 * - tahy nad subjekty člověka a všech, kteří se do něj sloučili (jeho místnosti a zakázky; které to jsou, říká subjekt návrhu
 *   {@see SubjectsOfPersons}, stejná definice jako u výmazu návrhů, a druhy mají v obou registrech stejné jméno), se
 *   smažou i s kroky a pamětí nástrojů; tahy ostatních subjektů (rozhovor řemeslníka, firma) zůstanou jako kostra,
 * - u zakázky, která mezitím přešla na jiného zákazníka, se smažou tahy z doby, kdy byla vymazaného ({@see JobTenures}, #1570),
 * - záznamy volání modelu ({@see ModelCallErasure}) a paměť nástrojů ({@see ToolMemoryErasure}) se smažou za celou
 *   firmu: nesou text bez vazby na člověka, takže je podle něj najít nejde. Zůstanou jen záznamy volání, ze kterých
 *   čte cizí tah, který právě běží (tah jiného zákazníka, řemeslníka): bez nich by skončil zálohou,
 * - co do rozhovoru řemeslníka a do deníku zapsal až po výmazu tah, který při něm běžel, smaže {@see EraseLateWrites}.
 *
 * Dokud některý tah z doby před výmazem běží, job se vrací do fronty a po jeho konci proběhne celý ještě jednou: smaže tak
 * i jeho odpověď, záznamy volání a paměť nástrojů. Pokusy mezi tím jen čekají a nemažou nic, paměť nástrojů a shrnutí jsou
 * celé firmy a Bára by o ně přicházela pořád dokola. Čeká nejvýš {@see self::$tries} pokusů, asi hodinu, a naposled smaže,
 * co najde; tah, který by běžel déle, po sobě záznamy nechá do konce jejich retence a odpověď v rozhovoru zůstane.
 *
 * Běží po potvrzení výmazu, takže nedrží zámek člověka. Každé smazání jde zopakovat, proto se job po pádu nebo výjimce
 * pustí znovu a nic nerozbije; nový tah nad místností vymazaného mezitím nevznikne (stráž subjektu místnosti).
 */
final class EraseTurnLog implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    public int $maxExceptions = 5;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Vteřiny čekání na běžící tah; s každým pokusem o tolik déle. */
    private const int WAIT = 60;

    public function __construct(public string $companyId, public string $personId)
    {
        $this->onQueue('assistant');
    }

    public function handle(ProposalSubjects $subjects, TurnLogErasure $turns, ModelCallErasure $modelCalls, ToolMemoryErasure $toolMemory, JobTenures $tenures, EventLog $events, Actions $actions): void
    {
        // Před mazáním: tah, který doběhne během něj, dostane ještě jeden průchod.
        $unfinished = CompanyContext::run($this->companyId, fn (): bool => $this->turnRunsSinceBefore($events->latestOf(PersonErased::class, [$this->personId])[$this->personId] ?? null));
        $waits = $unfinished && $this->attempts() < $this->tries;
        if ($waits && $this->attempts() > 1) {
            $this->release(self::WAIT * $this->attempts());

            return;
        }
        // Než zmizí tahy nad subjekty vymazaného: jejich záznamy se podle nich hledají.
        $late = $actions->run(Actor::system($this->companyId), new EraseLateWrites($this->personId));
        if (! $late->ok()) {
            throw new LogicException("Výmaz u běžících tahů neprošel: {$late->reason}");
        }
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
        if ($waits) {
            $this->release(self::WAIT * $this->attempts());
        }
    }

    /** Běží ve firmě z kontextu tah, který začal před výmazem `$erased`? ID tahu i události je uuid7. */
    private function turnRunsSinceBefore(?StoredEvent $erased): bool
    {
        return $erased !== null && DB::table('assistant_turns')->where('company_id', $this->companyId)->where('state', 'running')
            ->whereRaw(...(new InvocationPeriod(until: $erased->id))->condition())->exists();
    }
}
