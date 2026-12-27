<?php

namespace App\Domain\Rules\Authorization;

/**
 * Rozhodnutí o úkonu ({@see Authorization::decide()}, ADR 0051): nese najednou provedení, informování a dohody, které
 * rozhodly. Každý tazatel čte svou část: brána povolení, fronta zákaz, oznámení informování.
 */
final readonly class Decision
{
    /** @param  list<Reason>  $reasons */
    public function __construct(
        public Execution $execution,
        public Inform $inform,
        /** Dohody, které o úkonu něco řekly, v pořadí druhů; prázdné, když žádná neplatí. */
        public array $reasons,
    ) {}

    /** Bez dohody: Bára se zeptá a řemeslník se o úkonu dozví. */
    public static function withoutAgreement(): self
    {
        return new self(Execution::RequireApproval, Inform::Alert, []);
    }

    public function allowed(): bool
    {
        return $this->execution === Execution::Allow;
    }

    /** První dohoda, která o provedení řekla `$says` (zákaz, „zeptej se“), nebo `null`. */
    public function reason(Execution $says): ?Reason
    {
        return array_find($this->reasons, fn (Reason $reason): bool => $reason->says === $says);
    }
}
