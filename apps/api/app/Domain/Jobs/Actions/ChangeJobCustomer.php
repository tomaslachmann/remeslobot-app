<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Jobs\CustomerChange\CustomerChangeBlocker;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Jobs\JobsServiceProvider;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;

/**
 * Přepíše zákazníka rozdělané zakázky na jiného člověka téže firmy (oprava omylu při zakládání).
 * Nic se nepřesouvá: místnost zákazníka zakázka nedrží sloupcem ({@see JobCustomerRoom}),
 * takže rozhovor o zakázce jde za novým zákazníkem a dřívější zprávy zůstávají v místnosti původního.
 * Nový zákazník dostane roli zákazník, když ji nemá, jako při {@see CreateJob}.
 *
 * Změna se odmítne, když zakázka drží vazbu, kterou by změna zákazníka obrátila v nesmysl; vazby
 * jsou moduly {@see CustomerChangeBlocker} (odeslaná nabídka, vystavený doklad, platný odkaz do
 * portálu, termín držící čas) a odmítnutí `customer_change_blocked` nese jejich kódy v `blockers`.
 * Vystavené doklady se nemění nikdy (ADR 0003). Sloučený člověk je `person_merged`, člověk z jiné firmy 404,
 * kontaktní osoba téže zakázky `customer_is_contact` (napřed ji odeber), uzavřená zakázka `job_closed`.
 * Stejný zákazník nic nemění, ani verzi, ani událost.
 *
 * Odmítnutí: `job_closed`, `person_merged`, `customer_is_contact`, `customer_change_blocked`.
 */
final readonly class ChangeJobCustomer implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion
{
    public function __construct(
        public string $jobId,
        public string $customerPersonId,
        public int $expectedVersion,
    ) {}

    /** Brána hlídá stávajícího zákazníka: zakázku cizího zákazníka jiný nepřevezme. */
    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = LockedAggregate::find(Job::class, $this->jobId);
        AggregateVersion::expect($job, $this->expectedVersion);
        if (strtolower($job->customer_person_id) === strtolower($this->customerPersonId)) {
            return ['job_id' => $job->id, 'customer_person_id' => $job->customer_person_id, 'version' => $job->version];
        }
        if (app(JobStatusPolicy::class)->isTerminal($job->status)) {
            throw new Rejection('job_closed', 'Uzavřené zakázce se zákazník nemění.');
        }
        $this->refuseWhenBlocked($job);

        if (! RoleAssignment::query()->where('person_id', $this->customerPersonId)->where('role', PersonRole::Customer)->exists()) {
            // Zamkne člověka pro zápis dřív než sdílený zámek níž, ať se zámek v transakci nezesiluje.
            (new AddPersonRole($this->customerPersonId, PersonRole::Customer))->handle($context);
        }
        $customer = UnmergedPerson::share($this->customerPersonId);
        if (JobContact::query()->where('job_id', $job->id)->where('person_id', $customer->id)->exists()) {
            throw new Rejection('customer_is_contact', 'Tenhle člověk je u zakázky kontaktní osoba; nejdřív ho odeber.');
        }

        return JobRecords::changeCustomer($context, $job, $customer, $this->expectedVersion);
    }

    /** @throws Rejection */
    private function refuseWhenBlocked(Job $job): void
    {
        $blockers = [];
        foreach (app()->tagged(JobsServiceProvider::CUSTOMER_CHANGE_BLOCKERS) as $blocker) {
            if ($blocker instanceof CustomerChangeBlocker && $blocker->blocks($job->id)) {
                $blockers[] = $blocker->code();
            }
        }
        if ($blockers !== []) {
            throw new Rejection('customer_change_blocked', 'Zákazníka zakázky už změnit nejde: drží vazby na původního zákazníka.', ['blockers' => $blockers]);
        }
    }
}
