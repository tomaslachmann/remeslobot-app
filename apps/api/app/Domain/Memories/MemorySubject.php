<?php

namespace App\Domain\Memories;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Membership;
use App\Domain\Jobs\Job;
use App\Domain\People\Merge\UnmergedPerson;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * O kom nebo o čem paměť je (CONTEXT: Paměť, datový model §3): o člověku („zvonit dvakrát, mají
 * psa“), o zakázce („klíče pod rohožkou“), o řemeslníkovi („mezi 12 a 13 má klid“), nebo bez
 * vazby. Člověk, zakázka i řemeslník mají vlastní sloupec se složeným cizím klíčem ve firmě.
 * Řemeslník je konkrétní člen firmy: co Bára ví o jednom, nepatří do rozhovoru s druhým. Paměť
 * bez vazby je společná firmě a žádné ID nenese. Stejné hodnoty hlídá CHECK
 * `memories_subject_type_check`.
 */
enum MemorySubject: string
{
    case Person = 'person';
    case Job = 'job';
    case Tradesman = 'tradesman';
    case None = 'none';

    /** Sloupec tabulky `memories` s ID subjektu; `null` = subjekt žádné ID nemá. */
    public function column(): ?string
    {
        return match ($this) {
            self::Person => 'person_id',
            self::Job => 'job_id',
            self::Tradesman => 'user_id',
            self::None => null,
        };
    }

    /**
     * Ověří, že subjekt s tímto ID ve firmě z kontextu je: člověk, zakázka, nebo aktivní člen.
     * Cizí nebo neexistující ID není ničí (404), stejně jako u {@see AggregateLookup}. Člověka zamkne
     * do konce transakce a sloučeného odmítne (`person_merged`, {@see UnmergedPerson}). Zakázka zamkne svého zákazníka:
     * paměť k zakázce vymazaného se odmítne stejně jako paměť o něm (`person_erased`, #296).
     *
     * @throws ModelNotFoundException
     * @throws Rejection
     */
    public function mustExist(string $id): void
    {
        $found = match ($this) {
            self::Person => UnmergedPerson::share($id)->exists,
            self::Job => self::jobOfLivingCustomer($id),
            self::Tradesman => Membership::activeFor($id) !== null,
            self::None => false,
        };

        if (! $found) {
            throw new ModelNotFoundException("Subjekt paměti ({$this->value}) ve firmě není.");
        }
    }

    /** @throws Rejection */
    private static function jobOfLivingCustomer(string $id): bool
    {
        $job = AggregateLookup::find(Job::class, $id);
        UnmergedPerson::refuseErased(UnmergedPerson::shareCurrent($job->customer_person_id));

        return true;
    }
}
