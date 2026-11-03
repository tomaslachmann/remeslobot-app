<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\SignIn\SignInRejected;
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
     * Jediná kontrola souhlasů při registraci: dané musí být všechny registrované a nic navíc.
     *
     * @param  list<string>  $given
     *
     * @throws SignInRejected chybějící nebo neznámý souhlas
     */
    public function assertGiven(array $given): void
    {
        if ($this->missingFrom($given) !== [] || array_diff($given, $this->names()) !== []) {
            throw SignInRejected::consentsRequired();
        }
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
