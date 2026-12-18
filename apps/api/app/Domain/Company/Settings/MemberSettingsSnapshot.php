<?php

namespace App\Domain\Company\Settings;

use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Persona\TradesmanAddress;

/**
 * Nastavení firmy a jednoho jejího člena tak, jak je čte aplikace (#1648): obor a region firmy, její pracovní doba,
 * vlastní pracovní doba člena (`null`, dokud ji nemá) a jeho výchozí místo (`null`, dokud ho neřekl).
 * Firma bez pracovní doby má prázdný týden, ne chybu.
 * Oslovení člena (`memberships.address_form`, #1646) je tykání, dokud neřekl jinak.
 * Oslovení v rozhovoru (`memberships.salutation`, #1651) je `null`, dokud ho neřekl.
 */
final readonly class MemberSettingsSnapshot
{
    public function __construct(
        public ?string $trade,
        public ?string $region,
        public string $timezone,
        public WorkingWeek $companyWeek,
        public ?WorkingWeek $memberWeek,
        public ?HomeBase $homeBase,
        public TradesmanAddress $address,
        public ?string $salutation = null,
    ) {}

    /** Týden, podle kterého se členovi nabízí čas: jeho vlastní nahrazuje firemní. */
    public function effectiveWeek(): WorkingWeek
    {
        return $this->memberWeek ?? $this->companyWeek;
    }
}
