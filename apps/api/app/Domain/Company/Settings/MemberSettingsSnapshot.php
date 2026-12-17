<?php

namespace App\Domain\Company\Settings;

use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\HomeBase\HomeBase;

/**
 * Nastavení firmy a jednoho jejího člena tak, jak je čte aplikace (#1648): obor a region firmy, její pracovní doba,
 * vlastní pracovní doba člena (`null`, dokud ji nemá) a jeho výchozí místo (`null`, dokud ho neřekl).
 * Firma bez pracovní doby má prázdný týden, ne chybu.
 *
 * TODO(#1646): oslovení a tykání člena (`memberships.address_form`) přibude, až je zavede #1646; tady ho nikdo nečte.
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
    ) {}

    /** Týden, podle kterého se členovi nabízí čas: jeho vlastní nahrazuje firemní. */
    public function effectiveWeek(): WorkingWeek
    {
        return $this->memberWeek ?? $this->companyWeek;
    }
}
