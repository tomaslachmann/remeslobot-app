<?php

namespace App\Domain\Rules\Authorization;

/**
 * Rozhodnutí o úkonu ({@see Authorization::decide()}, ADR 0051): nese najednou provedení, informování a dohody, které
 * rozhodly. Provedení platí pro každý úkon: brána čte povolení, fronta zákaz a „napřed ukaž“, oznámení informování.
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

    /** Úkon s oblastí bez dohody: Bára se zeptá a řemeslník se o úkonu dozví. */
    public static function withoutAgreement(): self
    {
        return new self(Execution::RequireApproval, Inform::Alert, []);
    }

    /**
     * Provedení úkonu, o kterém žádný druh dohod nemluví. Úkon s oblastí se ptá, jestli ho Bára smí provést sama: bez
     * dohody se zeptá. Úkon bez oblasti (odpověď zákazníkovi, zpráva, která už čeká ve frontě) se na samostatnost neptá,
     * o té rozhodl jeho vznik: když ho žádná dohoda nedrží, smí proběhnout.
     */
    public static function unvoiced(Act $act): self
    {
        return $act->area === null ? new self(Execution::Allow, Inform::Alert, []) : self::withoutAgreement();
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
