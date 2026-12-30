<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleInEffect;

/**
 * Zákazy z vlastních dohod řemeslníka, které smí jeho „ano“ na kartě pustit pro jednu zprávu: karta je řekne všechny. Zákaz,
 * který se zprávy týká jistě, jen když ji sám chtěl (scénář 24, {@see CustomerWriting::liftable()}); proto nese odmítnutí pro
 * model, když se ukáže, že ji nechtěl. Bez odmítnutí jde jen o zákazy zakázek, u kterých se neví, jestli se jich zpráva týká
 * (scénář 14): na ty se Bára zeptá, i když píše sama od sebe.
 */
final readonly class LiftableBan
{
    /** @param  non-empty-list<Reason>  $bans */
    public function __construct(private array $bans, public ?string $refusal = null) {}

    /** @return list<RuleInEffect> zákazy, které se zprávy týkají jistě */
    public function certain(): array
    {
        return $this->rules(possible: false);
    }

    /** @return list<RuleInEffect> zákazy zakázek, u kterých se to neví */
    public function possible(): array
    {
        return $this->rules(possible: true);
    }

    /** @return list<string> ID verzí, které „ano“ pustí */
    public function versions(): array
    {
        return array_map(fn (Reason $ban): string => (string) $ban->rule->versionId, $this->bans);
    }

    /** @return list<RuleInEffect> */
    private function rules(bool $possible): array
    {
        return array_values(array_map(fn (Reason $ban): RuleInEffect => $ban->rule, array_filter($this->bans, fn (Reason $ban): bool => $ban->target->possible === $possible)));
    }
}
