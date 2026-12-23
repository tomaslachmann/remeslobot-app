<?php

namespace App\Domain\Costs\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Events\CostCorrected;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro náklady (#1569, ADR 0040): nákladům u jeho zakázek zmizí popis, volná slova řemeslníka,
 * která zákazníka můžou jmenovat. Náklad sám zůstane se zakázkou, částkou, datem, dodavatelem, účtenkou i jejími
 * položkami: je to podklad pro účetní a o zákazníkovi nic neříká. Zrušený náklad ztratí popis taky. Režie (náklad
 * bez zakázky) se nemění. Popis zmizí i ze vstupů příkazů, které ho zapsaly nebo opravily (#1570), a to i u nákladu,
 * který mezitím přešel k jiné zakázce ({@see CostCorrected}): z textu nejde poznat, komu patřil.
 *
 * Zápis popisu k zakázce drží jejího zákazníka zamčeného ({@see RecordCost::assertValues()}), takže se během výmazu
 * nevrátí. Zakázky se zamykají před náklady ({@see JobCustomer::lockJobsOf()}); oprava nákladu drží stejné pořadí
 * ({@see CorrectCost}).
 */
final readonly class CostsErasureStep implements ErasureStep
{
    public function __construct(private EventLog $events) {}

    public function name(): string
    {
        return 'costs';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobIds = JobCustomer::lockJobsOf($personIds);
        DB::table('costs')->whereIn('job_id', $jobIds)->whereNotNull('description')
            ->update(['description' => null, 'updated_at' => now(), 'version' => DB::raw('version + 1')]);

        /** @var list<string> $costIds */
        $costIds = DB::table('costs')->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();
        foreach ($jobIds as $jobId) {
            $moved = $this->events->matching(CostCorrected::class, ['previous_job_id' => $jobId]);
            $costIds = [...$costIds, ...array_map(fn (StoredEvent $event) => $event->aggregateId, $moved)];
        }
        InvocationInput::redact($context, RecordCost::class, ['jobId' => $jobIds], ['cost_id' => $costIds]);
        InvocationInput::redact($context, CorrectCost::class, ['jobId' => $jobIds, 'costId' => $costIds]);
    }
}
