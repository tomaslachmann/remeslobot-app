<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Domain\Rules\Kinds\RuleKinds;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Nabídky z pozorování, které řemeslník na kartě „Mám si to pamatovat?“ odmítl ({@see LearningContent::DISCARD}):
 * odmítnutí se pamatuje měsíc (#1215, návrh #1207 §2.6; „Za měsíc“, zakladatel 18. 11. 2026). Odmítnutí zůstává
 * v záznamu návrhu, žádná nová tabulka; tohle je jediné čtení pro pojistku i pro postřeh `declined_offers` ve složce.
 *
 * Pojistka kódu platí jen u nabídky s pevným cílem: druh dohody, u kterého na rozsahu platí nejvýš jedna ({@see RuleKind::stacks()}
 * nepravda, třeba tón), má cíl `druh|rozsah|ID`; protože cílem je druh, rozsah a ID, ne věta, je po „Ne“ na tónu do měsíce zastavená i opačná nabídka tónu na stejném rozsahu (záměr). Volná dohoda cíl nemá, každá je jiná věc, a to, jestli jde o totéž
 * jinými slovy, pozná jen model (ADR 0041): ten odmítnutí vidí v postřezích. Nabídka se zastaví, když všechny její
 * cíle už řemeslník v lhůtě odmítl; nový rozsah je nová otázka. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class OfferRefusals
{
    /** Jak dlouho se odmítnutí pamatuje. */
    public const int MONTHS = 1;

    public function __construct(private RuleKinds $kinds) {}

    /** Začátek lhůty: odmítnutí od tohoto okamžiku se pamatují. */
    public static function since(): CarbonImmutable
    {
        return now()->toImmutable()->subMonthsNoOverflow(self::MONTHS);
    }

    /**
     * Karty naučení, na které řemeslník odpověděl „Ne“ od `$since`, nejnovější první.
     *
     * @return Builder<Proposal>
     */
    public static function cards(CarbonImmutable $since): Builder
    {
        return self::only(SettledCards::ofCompany($since));
    }

    /**
     * Z vyřízených karet `$cards` jen odmítnuté nabídky.
     *
     * @param  Builder<Proposal>  $cards
     * @return Builder<Proposal>
     */
    public static function only(Builder $cards): Builder
    {
        return $cards->where('outcome', SettlementOutcome::Answered)
            ->where('payload->kind', LearningContent::NAME)
            ->where('answer->option', LearningContent::DISCARD);
    }

    /**
     * Cíle nabídky druhu `$ruleKind` na `$scopes` (typ a ID rozsahu); prázdné, když druh pevný cíl nemá.
     *
     * @param  list<array<string, mixed>>  $scopes
     * @return list<string>
     */
    public function targets(string $ruleKind, array $scopes): array
    {
        $kind = $this->kinds->find($ruleKind);
        if ($kind === null || $kind->stacks()) {
            return [];
        }

        return array_values(array_unique(array_map(
            fn (array $scope): string => implode('|', [$ruleKind, self::text($scope['scope_type'] ?? null), self::text($scope['scope_id'] ?? null)]),
            $scopes,
        )));
    }

    /**
     * Karta s odmítnutím, kvůli které se nabídka nemá opakovat; `null`, když nic nebrání. Zastaví ji jen to, že
     * všechny její cíle už řemeslník v lhůtě odmítl.
     *
     * @param  list<array<string, mixed>>  $scopes
     */
    public function refusing(string $ruleKind, array $scopes): ?Proposal
    {
        $targets = $this->targets($ruleKind, $scopes);
        if ($targets === []) {
            return null;
        }
        $declined = [];
        foreach (self::cards(self::since())->get() as $card) {
            /** @var list<array<string, mixed>> $offered */
            $offered = is_array($card->payload['scopes'] ?? null) ? array_values(array_filter($card->payload['scopes'], is_array(...))) : [];
            foreach ($this->targets(self::text($card->payload['rule_kind'] ?? null), $offered) as $target) {
                $declined[$target] ??= $card;
            }
        }

        return count(array_diff($targets, array_keys($declined))) === 0 ? $declined[$targets[0]] : null;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
