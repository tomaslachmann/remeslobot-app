<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\UnconfirmedTwoSlots;

use App\Domain\Appointments\Releases\UnconfirmedTwoSlotsTemplate;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReleasedAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;

/**
 * Zpráva po uvolnění termínu, který zákazník do lhůty nepotvrdil, a dva jiné časy ({@see UnconfirmedTwoSlotsTemplate},
 * #231). Model dá jen ID uvolněného termínu; jestli ho uvolnila Bára podle dohody nebo systém, ne řemeslník,
 * ověří {@see ReleasedAppointment::unconfirmed()} a oba časy spočítá kód z kalendáře. Obsazený čas zprávu před odesláním
 * stáhne stejně jako omluvu (`SlotsStillFreeRecheck`). Bez dvou časů se Bára zákazníka zeptá vlastními slovy.
 */
final readonly class UnconfirmedTwoSlotsOffer implements TemplateOffer
{
    /** TODO(#746): eval textu pro model. */
    public const string NO_SLOTS = 'Dva jiné volné časy pro termín %s v kalendáři nejsou; nic neodešlo. Napiš zákazníkovi vlastními slovy (write_customer), že se termín uvolnil, protože ho včas nepotvrdil, a zeptej se, kdy by se mu to hodilo.';

    public function __construct(private ReleasedAppointment $appointments) {}

    public function name(): string
    {
        return UnconfirmedTwoSlotsTemplate::NAME;
    }

    public function description(): string
    {
        return 'zpráva, že se termín uvolnil, protože ho zákazník včas nepotvrdil, a dva jiné volné časy z kalendáře řemeslníka; ne když ho uvolnil řemeslník (tvrzení appointment: uvolněný termín zákazníka, časy dopočítá kód)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['appointment'] ?? '';
        $appointment = $this->appointments->unconfirmed($id, $focus);

        return is_string($appointment) ? $appointment : ($this->appointments->twoSlots($appointment) ?? sprintf(self::NO_SLOTS, $id));
    }

    public function jobId(array $ids): ?string
    {
        return SubjectAppointment::jobId($ids);
    }

    /** Klíč nese ID termínu, ne časy, stejně jako u omluvy. */
    public function messageKey(array $ids, string $key): string
    {
        return $this->appointments->key($ids, $key);
    }
}
