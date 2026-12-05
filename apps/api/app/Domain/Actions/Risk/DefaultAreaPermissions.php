<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Actor;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Povolení oblasti podle výchozí samostatnosti (#1791): oblast typu z registru ({@see ActionAreas}), úroveň z modulu
 * oblasti ({@see ActionArea::defaultLevel()}). Oblast termínů udělá a dá vědět, ostatní se zeptají; platí pro každou
 * firmu bez dat. Zakladatel 5. 12. 2026: „DELAME AUTONOM,NIOHO ASISTENTA HALO, NE VSUDE BUDE POTVRZENI“.
 *
 * - Typ bez deklarace oblasti povolení nedostane (TODO(#1612)); šablona zprávy, jejíž riziko brána čte z třídy oblasti
 *   šablony (`MessageTemplate::area()`), oblast akce nedeklaruje, takže šablona z myšlení jde dál na kartu.
 * - Zákazník „mluvím jen já“ povolení nedostane (rozhodl orchestrátor 5. 12. 2026): řemeslník s ním chce mluvit sám.
 *
 * TODO(#1446): dohoda o samostatnosti s rozsahem (firma, zákazník) přebije výchozí úroveň v {@see self::level()};
 * parťák za uživatele přitom nesmí dostat víc, než smí uživatel sám (TODO(#194)).
 */
final readonly class DefaultAreaPermissions implements AreaPermissions
{
    public function __construct(private ActionAreas $areas) {}

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        $area = $this->areas->of($type);
        if ($area === null || ! $this->level($area)->grants()) {
            return false;
        }

        if ($personId === null) {
            return true;
        }

        // Bez firmy aktéra režim zákazníka přečíst nejde: povolení se nedá (fail-closed).
        return $actor->companyId !== null && ! $this->silent($actor->companyId, $personId);
    }

    private function level(ActionArea $area): AutonomyLevel
    {
        return $area->defaultLevel();
    }

    /** Je zákazník (i sloučený do jiného) v režimu „mluvím jen já“? */
    private function silent(string $companyId, string $personId): bool
    {
        return CompanyContext::run($companyId, function () use ($personId): bool {
            $person = Person::query()->find(PersonMerge::currentId($personId));

            return $person !== null && RoomCustomer::silentPerson($person);
        });
    }
}
