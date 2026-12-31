<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Actions\Targets\EntityRef;

/** Co modul typu rozsahu ví o jedné své entitě ({@see ScopeType::resolve()}). */
final readonly class Resolved
{
    /** @param  list<EntityRef>  $within */
    public function __construct(
        /** Širší rozsahy, do kterých entita patří: zakázka ke svému zákazníkovi, člověk ke svým rolím a skupinám. */
        public array $within,
        /** Jde pro entitu získat povolení nebo ztišení z dohody? Zákazy a „zeptej se“ pro ni platí vždy. */
        public bool $grantable,
    ) {}
}
