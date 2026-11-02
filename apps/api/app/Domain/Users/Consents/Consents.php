<?php

namespace App\Domain\Users\Consents;

use App\Support\Registry\NamedRegistry;

/**
 * Registr povinných souhlasů.
 *
 * @extends NamedRegistry<Consent>
 */
final class Consents extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Souhlas';
    }

    protected function type(): string
    {
        return Consent::class;
    }

    /**
     * Povinné souhlasy, které mezi danými chybí.
     *
     * @param  list<string>  $given
     * @return list<string>
     */
    public function missingFrom(array $given): array
    {
        return array_values(array_diff($this->names(), $given));
    }
}
