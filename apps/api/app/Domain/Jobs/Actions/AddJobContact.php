<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;

/**
 * Připojí k zakázce kontaktní osobu (CONTEXT: Kontaktní osoba) s volitelnou poznámkou.
 * Přidání je množinové: táž osoba u téže zakázky už podruhé nevznikne a verze se neposune.
 * Člověk z jiné firmy je 404, ne tichý záznam bez vazby (složený cizí klíč to drží i v databázi).
 */
final readonly class AddJobContact implements Action
{
    public function __construct(
        public string $jobId,
        public string $personId,
        public ?string $note = null,
    ) {}

    public function handle(ActionContext $context): array
    {
        $job = LockedAggregate::find(Job::class, $this->jobId);
        $person = AggregateLookup::find(Person::class, $this->personId);

        return JobRecords::addContact($context, $job, $person, $this->note);
    }
}
