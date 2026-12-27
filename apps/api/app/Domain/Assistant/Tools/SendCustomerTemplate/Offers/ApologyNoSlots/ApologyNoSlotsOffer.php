<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyNoSlots;

use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Replies\Waiting\WaitingForTradesman;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReleasedAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;

/**
 * Omluva bez jiných časů z myšlení ({@see ApologyNoSlotsTemplate}, #231 část 4): termín zákazníka nevyšel
 * ({@see ReleasedAppointment}) a dva jiné volné časy kalendář nemá. Jiný čas zákazníkovi domluví řemeslník. Věta „ozve se
 * vám s jiným časem“ slibuje za něj, proto odejde, jen když o věci ví: u něj čeká karta nebo otázka, na kterou se ještě
 * neozval ({@see WaitingForTradesman::cardWaits()}, stejně jako u {@see ReceiptConfirmationOffer}, review #1349 S1).
 * Samotné oznámení nestačí, z toho neplyne, že má zákazníkovi nabídnout jiný čas (rozhodnutí orchestrátora).
 * Že časy opravdu nejsou, nabídka nehlídá: kdy se hodí která omluva, posoudí model (`apology_two_slots` bez dvou časů
 * odmítne sama).
 */
final readonly class ApologyNoSlotsOffer implements TemplateOffer
{
    public const string TRADESMAN_UNAWARE = 'Řemeslník zatím neví, že má zákazníkovi nabídnout jiný čas (nečeká u něj karta ani otázka), omluva „ozve se vám s jiným časem“ by neseděla a neodešla. Nejdřív se ho zeptej (ask_for_decision), jaký jiný čas zákazníkovi nabídne.';

    public function __construct(private ReleasedAppointment $appointments, private WaitingForTradesman $waiting) {}

    public function name(): string
    {
        return ApologyNoSlotsTemplate::NAME;
    }

    public function description(): string
    {
        return 'omluva, že termín nakonec nevyjde a řemeslník se ozve s jiným časem, bez nabídky času; když dva jiné volné časy pro apology_two_slots nejsou a řemeslníka ses už zeptala, jaký jiný čas nabídne (tvrzení appointment: uvolněný termín zákazníka)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $appointment = $this->appointments->find($ids['appointment'] ?? '', $focus);
        if (is_string($appointment)) {
            return $appointment;
        }
        // Bez místnosti zákazníka nástroj nabídku nevolá (`NO_CUSTOMER` dřív).
        $room = $focus['room_id'];
        if ($room === null || ! $this->waiting->cardWaits($room, null)) {
            return self::TRADESMAN_UNAWARE;
        }

        return [AppointmentTime::in(Company::current()->timezone, $appointment->startsAt())];
    }

    public function jobId(array $ids): ?string
    {
        return SubjectAppointment::jobId($ids);
    }

    public function messageKey(array $ids, string $key): string
    {
        return $this->appointments->key($ids, $key);
    }
}
