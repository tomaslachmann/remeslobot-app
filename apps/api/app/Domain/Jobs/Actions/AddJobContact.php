<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\UnmergedPerson;

/**
 * Připojí k zakázce kontaktní osobu (CONTEXT: Kontaktní osoba) s volitelnou poznámkou.
 * Přidání je množinové: táž osoba u téže zakázky už podruhé nevznikne a verze se neposune
 * (nová poznámka se v tom případě ignoruje; akce na úpravu poznámky zatím není).
 * Zákazník sám kontaktní osobou být nemůže; člověk z jiné firmy je 404, ne tichý záznam
 * bez vazby (složený cizí klíč to drží i v databázi), sloučený odmítnutí `person_merged`.
 * Poznámka k zakázce vymazaného zákazníka se odmítne (`person_erased`), připojit osobu bez poznámky jde.
 */
final readonly class AddJobContact implements Action, ConcernsCustomer, FreeForUser, PersonalInput
{
    public function __construct(
        public string $jobId,
        public string $personId,
        public ?string $note = null,
    ) {}

    public static function personalInput(): array
    {
        return ['note'];
    }

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Člověk před zakázkou, ve stejném pořadí jako sloučení lidí.
        $person = UnmergedPerson::share($this->personId);
        $job = JobCustomer::lockForText($this->jobId, $this->note);

        if ($person->id === $job->customer_person_id) {
            throw new Rejection('contact_is_customer', 'Zákazník nemůže být kontaktní osobou vlastní zakázky.');
        }

        return JobRecords::addContact($context, $job, $person, $this->note);
    }
}
