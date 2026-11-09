<?php

namespace App\Domain\Memories;

use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Model;

/**
 * O kom nebo o čem paměť je (CONTEXT: Paměť, datový model §3): o člověku („zvonit dvakrát, mají
 * psa“), o zakázce („klíče pod rohožkou“), o řemeslníkovi („mezi 12 a 13 má klid“), nebo bez
 * vazby. Člověk a zakázka mají vlastní sloupec se složeným cizím klíčem ve firmě; řemeslník a
 * paměť bez vazby žádné ID nenesou. Stejné hodnoty hlídá CHECK `memories_subject_type_check`.
 */
enum MemorySubject: string
{
    case Person = 'person';
    case Job = 'job';
    case CompanyOwner = 'company_owner';
    case None = 'none';

    /**
     * Agregát, ke kterému paměť patří; `null` = subjekt žádné ID nemá.
     *
     * @return class-string<Model>|null
     */
    public function model(): ?string
    {
        return match ($this) {
            self::Person => Person::class,
            self::Job => Job::class,
            self::CompanyOwner, self::None => null,
        };
    }

    /** Sloupec tabulky `memories` s ID subjektu; `null` = subjekt žádné ID nemá. */
    public function column(): ?string
    {
        return match ($this) {
            self::Person => 'person_id',
            self::Job => 'job_id',
            self::CompanyOwner, self::None => null,
        };
    }
}
