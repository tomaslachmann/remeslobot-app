<?php

namespace App\Domain\Rules\Authorization;

/**
 * Rozhodnutí o úkonu ({@see Authorization::decide()}, ADR 0051): nese najednou provedení, informování a dohody, které
 * se s úkonem potkaly. Provedení platí pro každý úkon: brána čte povolení, fronta zákaz a „napřed ukaž“, oznámení informování.
 */
final readonly class Decision
{
    /** @param  list<Reason>  $reasons */
    public function __construct(
        public Execution $execution,
        public Inform $inform,
        /** Dohody, které o úkonu mluví, v pořadí druhů; i ty, které nerozhodly ({@see Reason::$overruled}). Prázdné, když žádná neplatí. */
        public array $reasons,
    ) {}

    /** Úkon s oblastí bez dohody: Bára se zeptá a řemeslník se o úkonu dozví. */
    public static function withoutAgreement(): self
    {
        return new self(Execution::RequireApproval, Inform::Alert, []);
    }

    public function allowed(): bool
    {
        return $this->execution === Execution::Allow;
    }

    /** První dohoda, která o provedení říká `$says` (zákaz, „zeptej se“) a nepřebila ji jiná, i když se s jinou střetla; `null`, když žádná. */
    public function reason(Execution $says): ?Reason
    {
        return array_find($this->reasons, fn (Reason $reason): bool => $reason->says === $says && ! $reason->overruled);
    }

    /** První dohoda, kvůli které úkon sám proběhnout nesmí: zakazuje ho, říká „zeptej se“, nebo se střetla s jinou; `null`, když žádná. */
    public function holding(): ?Reason
    {
        return array_find($this->reasons, fn (Reason $reason): bool => $reason->decides()?->stricterThan(Execution::Allow) === true);
    }

    /** Dohoda, která úkon zakázala (první v pořadí, jistá před tou, která se ho týkat jen může), když je rozhodnutí zákaz; jinak `null`. */
    public function denial(): ?Reason
    {
        return $this->execution !== Execution::Deny ? null
            : array_find($this->bans(), fn (Reason $ban): bool => ! $ban->target->possible) ?? $this->reason(Execution::Deny);
    }

    /**
     * Zákazy, které úkon drží, každá dohoda jednou a jistá před tou, která se ho týkat jen může.
     *
     * @return list<Reason>
     */
    public function bans(): array
    {
        $bans = array_filter($this->reasons, fn (Reason $reason): bool => $reason->decides() === Execution::Deny);
        usort($bans, fn (Reason $one, Reason $other): int => $one->target->possible <=> $other->target->possible);

        return array_values(array_filter($bans, fn (Reason $ban, int $at): bool => ! array_any(array_slice($bans, 0, $at), fn (Reason $earlier): bool => $earlier->rule->versionId === $ban->rule->versionId), ARRAY_FILTER_USE_BOTH));
    }

    /** Mluví o úkonu nějaká dohoda na rozsahu typu `$scopeType`? Bez ní na tom, které entity toho typu se týká, nezáleží. */
    public function dependsOn(string $scopeType): bool
    {
        return array_any($this->reasons, fn (Reason $reason): bool => $reason->rule->scopeType === $scopeType);
    }

    /**
     * Dvě dohody, kvůli jejichž střetu se Bára ptá ({@see Reason::$conflicts}): první střetlá v pořadí druhů a první, která
     * u téhož cíle říká opak, jedna z nich úkon povoluje. `null`, když se nic nestřetlo, nebo rozhodl zákaz odjinud.
     *
     * @return array{Reason, Reason}|null
     */
    public function crossing(): ?array
    {
        $crossed = $this->execution === Execution::RequireApproval ? array_values(array_filter($this->reasons, fn (Reason $reason): bool => $reason->conflicts)) : [];
        foreach ($crossed as $one) {
            $other = array_find($crossed, fn (Reason $reason): bool => $reason->target === $one->target && ($one->allows() || $reason->allows()) && Precision::opposed($one, $reason));
            if ($other !== null) {
                return [$one, $other];
            }
        }

        return null;
    }
}
