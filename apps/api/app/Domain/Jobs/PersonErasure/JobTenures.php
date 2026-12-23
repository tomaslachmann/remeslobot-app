<?php

namespace App\Domain\Jobs\PersonErasure;

use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Events\JobCustomerChanged;
use App\Domain\Jobs\Job;

/**
 * Kdy která zakázka patřila vymazávanému člověku (#1570): jediné místo, podle kterého kroky výmazu hledají vstupy
 * příkazů k jeho zakázkám ({@see InvocationInput::redact()}).
 *
 * Zakázka, která je jeho teď, mu patří bez omezení. Zakázce, která před výmazem přešla na jiného zákazníka
 * ({@see ChangeJobCustomer}), se vyprázdní jen vstupy zapsané, dokud byla jeho (zakladatel 23. 12. 2026: „Ano, vyprázdnit
 * i ta (Doporučeno)“); co se k ní zapsalo pro jiného zákazníka, zůstane. Kdy to bylo, říkají události
 * `job.customer_changed`; zakázka mohla k člověku přejít i víckrát.
 *
 * TODO(#1570): karty nad přepsanou zakázkou hledá krok návrhů dál jen podle současného zákazníka a příkaz schválený
 * z karty až po přepsání se počítá k novému, i když text vznikl dřív.
 */
final readonly class JobTenures
{
    public function __construct(private EventLog $events) {}

    /**
     * Volá se pod zámkem lidí. Současné zakázky se čtou před událostmi: zakázka, kterou souběžná změna mezitím převedla,
     * je pak aspoň v jednom z obou čtení.
     *
     * @param  non-empty-list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     * @return non-empty-list<JobTenure>
     */
    public function ofPersons(array $personIds): array
    {
        $current = array_values(Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->get(['id'])->map(fn (Job $job): string => $job->id)->all());

        return [new JobTenure($current, new InvocationPeriod), ...$this->ended($personIds)];
    }

    /**
     * Období, která skončila přechodem zakázky na jiného zákazníka. Začínají předchozím přechodem téže zakázky.
     *
     * @param  non-empty-list<string>  $personIds
     * @return list<JobTenure>
     */
    private function ended(array $personIds): array
    {
        $jobIds = [];
        foreach ($personIds as $personId) {
            foreach ($this->events->matching(JobCustomerChanged::class, ['previous_customer_person_id' => $personId]) as $change) {
                $jobIds[$change->aggregateId] = $change->aggregateId;
            }
        }
        $tenures = [];
        foreach ($jobIds as $jobId) {
            $after = null;
            foreach ($this->events->matching(JobCustomerChanged::class, aggregateId: $jobId) as $change) {
                if (in_array($change->payload['previous_customer_person_id'], $personIds, true)) {
                    $tenures[] = new JobTenure([$jobId], new InvocationPeriod($after, $change->id));
                }
                $after = $change->id;
            }
        }

        return $tenures;
    }
}
