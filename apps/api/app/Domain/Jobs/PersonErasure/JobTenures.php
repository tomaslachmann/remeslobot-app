<?php

namespace App\Domain\Jobs\PersonErasure;

use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Events\JobCustomerChanged;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Kdy která zakázka patřila vymazávanému člověku (#1570): jediné místo, podle kterého kroky výmazu hledají vstupy
 * příkazů k jeho zakázkám ({@see InvocationInput::redact()}), texty a karty, které u nich vznikly, a krok souborů
 * soubory těch zakázek (#1569).
 *
 * Vstupy ({@see self::ofPersons()}): zakázka, která je jeho teď, mu patří bez omezení, i s tím, co se k ní zapsalo pro
 * předchozího zákazníka. Soubory ({@see self::strictlyOfPersons()}) se mažou nenávratně, proto i u ní jen od chvíle,
 * kdy k němu přešla. Zakázce, která před výmazem přešla na jiného zákazníka
 * ({@see ChangeJobCustomer}), se vyprázdní jen vstupy zapsané, dokud byla jeho (zakladatel 23. 12. 2026: „Ano, vyprázdnit
 * i ta (Doporučeno)“); co se k ní zapsalo pro jiného zákazníka, zůstane. Kdy to bylo, říkají události
 * `job.customer_changed`; zakázka mohla k člověku přejít i víckrát.
 *
 * Stejně se poznají viditelné texty přepsané zakázky (zakladatel 23. 12. 2026: „Ano, v samostatném dílu (Doporučeno)“):
 * zmizí ty, které vznikly, dokud byla vymazaného, a od té doby je nikdo nepřepsal. Kdo a kdy text napsal, říká ID řádku
 * nebo události, obsah kód nečte (ADR 0041).
 *
 * TODO(#1570): příkaz schválený z karty až po přepsání se počítá k novému zákazníkovi, i když text vznikl dřív.
 * TODO(#1570): v dalším dílu smazat i paměť Báry a rozepsaný nepodepsaný předávací protokol z doby vymazaného (podepsaný
 * zůstává) a záznamy tahů Báry nad přepsanou zakázkou z té doby; teď zůstávají.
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

        return [new JobTenure($current, new InvocationPeriod), ...$this->formerOfPersons($personIds)];
    }

    /**
     * Jako {@see self::ofPersons()}, ale i současná zakázka jen od posledního přechodu, tedy bez období jiných zákazníků.
     * Dřívější období téhož člověka a sloučených do něj jsou mezi skončenými.
     *
     * @param  non-empty-list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     * @return non-empty-list<JobTenure>
     */
    public function strictlyOfPersons(array $personIds): array
    {
        $ended = $this->ofPersons($personIds);
        $current = array_shift($ended);
        $unchanged = $received = [];
        foreach ($current->jobIds as $jobId) {
            $changes = $this->events->matching(JobCustomerChanged::class, aggregateId: $jobId);
            if ($changes === []) {
                $unchanged[] = $jobId;
            } else {
                $received[] = new JobTenure([$jobId], new InvocationPeriod(after: end($changes)->id));
            }
        }

        return [new JobTenure($unchanged, new InvocationPeriod), ...$received, ...$ended];
    }

    /**
     * Období, která skončila přechodem zakázky na jiného zákazníka. Začínají předchozím přechodem téže zakázky.
     *
     * @param  list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     * @return list<JobTenure>
     */
    public function formerOfPersons(array $personIds): array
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

    /**
     * Zúží dotaz na řádky, které vznikly u zakázek z `$tenures` v jejich období; `$job` je sloupec s ID zakázky. ID řádku
     * je uuid7. Bez jediného období nevybere nic.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  list<JobTenure>  $tenures
     * @return Builder<TModel>
     */
    public static function writtenDuring(Builder $rows, array $tenures, string $job = 'job_id'): Builder
    {
        return $rows->where(function (Builder $written) use ($tenures, $job): void {
            $written->whereRaw('false');
            foreach ($tenures as $tenure) {
                $written->orWhere(fn (Builder $during) => $during->whereIn($job, $tenure->jobIds)->whereRaw(...$tenure->period->condition()));
            }
        });
    }
}
