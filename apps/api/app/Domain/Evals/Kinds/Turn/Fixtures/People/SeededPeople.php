<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\People;

use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Lidé ze seedu `fixtures.people`, jak na ně odkazují další seedy (zakázky, paměť): telefonem.
 */
final readonly class SeededPeople
{
    public function __construct(private PersonLookup $people) {}

    /**
     * ID člověka firmy běhu podle telefonu; `null`, když ho `fixtures.people` nezaložily.
     *
     * @param  string  $owner  čí telefon to je, do chyby („zakázky z `fixtures.jobs`“)
     *
     * @throws RuntimeException telefon není platný
     */
    public function idByPhone(TurnWorld $world, string $phone, string $owner): ?string
    {
        try {
            return CompanyContext::run($world->companyId, fn () => $this->people->byIdentifier('phone', $phone)?->id);
        } catch (InvalidIdentifier $invalid) {
            throw new RuntimeException("Telefon {$owner} není platný: {$invalid->getMessage()}", previous: $invalid);
        }
    }
}
