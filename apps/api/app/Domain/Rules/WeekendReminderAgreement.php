<?php

namespace App\Domain\Rules;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;

/**
 * Smí připomínky termínů i o víkendu, který řemeslník v okně zpráv výslovně zakázal (#1619)? Jediná pravda je dohoda firmy;
 * čte a zapisuje se ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
interface WeekendReminderAgreement
{
    /** Odpověď řemeslníka; `null` = neodpověděl, nebo dohodu ukončil. */
    public function allowed(): ?bool;

    /** ID poslední verze dohody, i když už skončila; `null`, dokud řemeslník neodpověděl. Odliší otázku po ukončení od té předchozí. */
    public function lastVersion(): ?string;

    /**
     * Zapíše odpověď řemeslníka jako dohodu firmy; opačnou platnou nahradí, stejná nic nezmění.
     *
     * @return array{rule_id: string, rule_version_id: string}
     *
     * @throws Rejection `tradesman_only`
     */
    public function answer(ActionContext $context, bool $allowed): array;
}
