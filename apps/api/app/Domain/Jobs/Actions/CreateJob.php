<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\JobSite;
use App\Domain\People\Person;
use App\Domain\Rooms\Channels\Channels;

/**
 * Založí zakázku ve stavu poptávka. Zdroj je jméno kanálu z registru {@see Channels}
 * (#22), nebo `manual` při ručním založení; jiný zdroj příkaz odmítne. Zákazník z jiné
 * firmy je 404, ne tichý záznam bez vazby (složený cizí klíč to drží i v databázi).
 *
 * Idempotenční klíč řeší `Actions::run`: druhé volání se stejným klíčem vrátí uložený
 * výsledek a nic nezaloží.
 */
final readonly class CreateJob implements Action
{
    public function __construct(
        public string $customerPersonId,
        public string $title,
        public ?JobSite $jobSite = null,
        public string $sourceChannel = 'manual',
    ) {}

    public function handle(ActionContext $context): array
    {
        $title = trim($this->title);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new Rejection('invalid_title', 'Zakázka musí mít název do 255 znaků.');
        }

        $channels = app(Channels::class);
        if (! in_array($this->sourceChannel, [...$channels->names(), 'manual'], true)) {
            throw new Rejection('invalid_source_channel', 'Neznámý zdroj poptávky.');
        }

        $customer = AggregateLookup::find(Person::class, $this->customerPersonId);
        $job = JobRecords::create($context, $customer, $title, $this->jobSite, $this->sourceChannel);

        return ['job_id' => $job->id, 'version' => $job->version];
    }
}
