<?php

namespace App\Domain\BusinessRegister;

/**
 * Hledání v registru pro seznámení i API: IČO se nejdřív ověří, jméno jde do registru beze
 * změny a výsledek má nejvýš `business_register.search_limit` shod.
 */
final readonly class RegisterSearch
{
    public function __construct(private BusinessRegister $register) {}

    /**
     * @throws InvalidIco hodnota není platné IČO (registr se neptá)
     */
    public function byIco(string $ico): Lookup
    {
        return $this->register->findByIco(Ico::parse($ico));
    }

    public function byName(string $query): Lookup
    {
        $limit = config('business_register.search_limit');

        return $this->register->searchByName($query, is_int($limit) && $limit > 0 ? $limit : 10);
    }

    /**
     * Subjekt, který řemeslník vybral ťuknutím: znovu z registru, ne z klienta.
     *
     * @throws InvalidIco hodnota není platné IČO
     * @throws RegisterRejected subjekt v registru není, zanikl, nebo registr neodpovídá
     */
    public function registered(string $ico): RegisteredBusiness
    {
        $business = $this->byIco($ico)->single();

        return $business->ceasedOn === null ? $business : throw RegisterRejected::ceased();
    }
}
