<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\LegalDocuments\LegalText;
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
     * Jediná kontrola souhlasů při registraci: dané musí být všechny registrované a nic navíc,
     * každý v aktuálním znění (verze i otisk) a s aktuálními texty obrazovky registrace (#177).
     *
     * Moje rozhodnutí (implementace): chybějící texty obrazovky registrace jsou
     * `consents_required` (bez nich nejde doložit, co uživatel odškrtl), jiné než aktuální
     * znění souhlasu i textů je `consents_outdated`.
     *
     * @param  LegalText  $registrationScreen  aktuální texty obrazovky registrace
     *
     * @throws SignInRejected chybějící nebo neznámý souhlas, chybějící texty obrazovky, staré nebo jiné znění
     */
    public function assertGiven(GivenConsents $given, LegalText $registrationScreen): void
    {
        $names = $given->names();

        if ($this->missingFrom($names) !== [] || $this->unknownIn($names) !== [] || $given->registrationScreen === null) {
            throw SignInRejected::consentsRequired();
        }

        foreach ($given->consents as $name => $reference) {
            if (! $this->get($name)->current()->matches($reference)) {
                throw SignInRejected::consentsOutdated();
            }
        }

        if (! $registrationScreen->matches($given->registrationScreen)) {
            throw SignInRejected::consentsOutdated();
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

    /**
     * Daná jména, která nejsou povinným souhlasem v registru.
     *
     * @param  list<string>  $given
     * @return list<string>
     */
    public function unknownIn(array $given): array
    {
        return array_values(array_diff($given, $this->names()));
    }
}
