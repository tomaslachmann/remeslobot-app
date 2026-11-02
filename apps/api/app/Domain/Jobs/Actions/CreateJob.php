<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobSource;
use App\Domain\People\Person;
use App\Domain\Rooms\Room;

/**
 * Založí zakázku ve stavu poptávka. Místnost zákazníka se připojí, pokud už existuje
 * (#22); když ne, zůstane prázdná a doplní ji tok, který ji založí. Zákazník z jiné firmy
 * je 404, ne tichý záznam bez vazby (složený cizí klíč to drží i v databázi).
 *
 * Idempotenční klíč řeší `Actions::run`: druhé volání se stejným klíčem vrátí uložený
 * výsledek a nic nezaloží.
 */
final readonly class CreateJob implements Action
{
    public function __construct(
        public string $customerPersonId,
        public string $title,
        public ?string $jobSiteAddress = null,
        public JobSource $sourceChannel = JobSource::Manual,
    ) {}

    public function handle(ActionContext $context): array
    {
        $title = trim($this->title);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new Rejection('invalid_title', 'Zakázka musí mít název do 255 znaků.');
        }

        $customer = AggregateLookup::find(Person::class, $this->customerPersonId);
        $roomId = Room::query()->where('person_id', $customer->id)->value('id');

        $job = JobRecords::create(
            $context,
            $customer,
            $title,
            JobSite::fromText($this->jobSiteAddress),
            $this->sourceChannel,
            is_string($roomId) ? $roomId : null,
        );

        return ['job_id' => $job->id, 'version' => $job->version];
    }
}
