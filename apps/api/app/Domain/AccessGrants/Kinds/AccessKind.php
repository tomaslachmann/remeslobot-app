<?php

namespace App\Domain\AccessGrants\Kinds;

use App\Domain\Actions\ActionContext;
use App\Support\Registry\Named;

/**
 * Druh přístupu (CONTEXT: Přístup): modul v registru {@see AccessKinds}. Jádro přístupů se podle druhu
 * nevětví: komu přístup patří a co se po odebrání smaže, říká modul. V pilotu jen druhy, které něco
 * dělají; schránka, banka, poloha a galerie přibudou jako modul až se svou funkcí (#77).
 */
interface AccessKind extends Named
{
    /**
     * Komu přístup patří, když o něm jedná uživatel `$userId`: jeho ID u přístupu telefonu, `null` u přístupu firmy.
     */
    public function holder(string $userId): ?string;

    /**
     * Smaže data, která parťák přístupem dostal (po odebrání přístupu). Běží uvnitř akce odebrání.
     *
     * @param  string|null  $holder  komu přístup patřil ({@see holder()})
     */
    public function forget(ActionContext $context, ?string $holder): void;
}
