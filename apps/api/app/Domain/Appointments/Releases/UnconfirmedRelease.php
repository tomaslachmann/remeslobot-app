<?php

namespace App\Domain\Appointments\Releases;

use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rules\Activities\OptionalActivity;

/**
 * Činnost „uvolňování nepotvrzených termínů“ (#2540): po lhůtě ({@see UnconfirmedAppointments}) i po prodloužené lhůtě
 * (časovač ReleaseUnconfirmed). Vypnutá termín drží, dokud ho řemeslník neuvolní nebo zákazník nepotvrdí. Termín, který už
 * začal, uzavře systém vždycky, rezervovat už není co. Dohodu zapnuto a vypnuto schválil zakladatel 31. 12. 2026
 * doslova, ostatní věty jsou podle jeho vzoru pro všechny činnosti.
 */
final readonly class UnconfirmedRelease implements OptionalActivity
{
    public const string NAME = 'unconfirmed_appointments';

    public function name(): string
    {
        return self::NAME;
    }

    /** Uvolnění patří do termínů: ani „termíny vyřizuj sama“ ho nezapne a karta to řekne. */
    public function action(): string
    {
        return ReleaseAppointment::class;
    }

    public function sentence(bool $enabled): string
    {
        return $enabled ? 'Nepotvrzené termíny po uplynutí lhůty uvolňuj.' : 'Nepotvrzené termíny sama neuvolňuj.';
    }

    public function staysOff(bool $agreed): string
    {
        return $agreed ? 'Nepotvrzené termíny ale dál uvolňovat nebudu, jak jsme se domluvili.' : 'Nepotvrzené termíny ale dál uvolňovat nebudu.';
    }

    public function endedOff(TradesmanAddress $address): string
    {
        return $address->pick('Dohodu zruším. Nepotvrzené termíny začnu uvolňovat, až mi řekneš.', 'Dohodu zruším. Nepotvrzené termíny začnu uvolňovat, až mi řeknete.');
    }
}
