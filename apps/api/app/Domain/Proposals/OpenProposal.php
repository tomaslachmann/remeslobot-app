<?php

namespace App\Domain\Proposals;

use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Rooms\CustomerMessages\CustomerMessage;

/**
 * Návrh, který čeká na rozhodnutí řemeslníka, s odpověďmi, které jeho druh nabízí (výpis pro
 * aplikaci, #170), s termíny, na které odkazuje (#614), s tím, kdo a co chtěl (#645), a s místností
 * zákazníka a jejím člověkem (#547): `roomId` `null` = návrh místnost nemá, `customer` `null` při
 * vyplněné `roomId` = místnost bez člověka (skryté číslo). `enquiries` jsou poptávky toho člověka,
 * které už mají místo realizace (#867): kam by se jelo, vidí řemeslník tam, kde rozhoduje.
 *
 * @phpstan-import-type AppointmentPart from AppointmentParts
 */
final readonly class OpenProposal
{
    /**
     * @param  list<AppointmentPart>  $appointments
     * @param  list<Job>  $enquiries
     */
    public function __construct(
        public Proposal $proposal,
        public AnswerOptions $options,
        public array $appointments,
        public ?CustomerMessage $customerMessage,
        public ?string $roomId,
        public ?Person $customer,
        public array $enquiries = [],
    ) {}
}
