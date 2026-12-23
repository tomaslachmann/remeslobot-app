<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Nabídky z pozorování, které řemeslník odmítl: „Ne“ na kartě „Mám si to pamatovat?“ ({@see LearningContent::DISCARD})
 * a zamítnutá karta dohody, kterou Bára nabídla sama s důkazem (příkaz s původem `proposal` a důkazem, #264; karta z věty řemeslníka nabídkou není):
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
        return $cards->where(fn (Builder $offers) => $offers
            ->where(fn (Builder $learning) => $learning->where('outcome', SettlementOutcome::Answered)
                ->where('payload->kind', LearningContent::NAME)
                ->where('answer->option', LearningContent::DISCARD))
            ->orWhere(fn (Builder $agreement) => $agreement->where('outcome', SettlementOutcome::Declined)
                ->where('payload->command->input->origin', RuleOrigin::Proposal->value)
                ->whereNotNull('payload->command->input->evidence')));
    }

    /**
     * Co odmítnutá karta `$card` nabízela, jedním tvarem pro oba druhy karet: slova nabídky, druh dohody, rozsahy
     * a parametry dohody (karta naučení parametry nenese).
     *
     * @return array{words: ?string, rule_kind: string, scopes: list<array<string, mixed>>, params: array<mixed>}
     */
    public static function offered(Proposal $card): array
    {
        $command = $card->payload['command'] ?? null;
        $agreement = is_array($command) ? $command['input'] ?? null : null;
        $offer = is_array($agreement)
            ? ['words' => $card->payload['text'] ?? null, 'rule_kind' => $agreement['kind'] ?? null, 'scopes' => [$agreement], 'params' => $agreement['params'] ?? null]
            : ['words' => $card->payload['change'] ?? null, 'rule_kind' => $card->payload['rule_kind'] ?? null, 'scopes' => $card->payload['scopes'] ?? null, 'params' => null];
        /** @var list<array<string, mixed>> $scopes */
        $scopes = is_array($offer['scopes']) ? array_values(array_filter($offer['scopes'], is_array(...))) : [];

        return [
            'words' => is_string($offer['words']) ? $offer['words'] : null,
            'rule_kind' => self::text($offer['rule_kind']),
            'scopes' => $scopes,
            'params' => is_array($offer['params']) ? $offer['params'] : [],
        ];
    }

    /**
     * Cíle nabídky druhu `$ruleKind` na `$scopes` (typ a ID rozsahu) v oblasti z `$params` (druh, kterého platí na
     * rozsahu jedna dohoda v každé oblasti: „Ne“ penězům nezastaví nabídku v termínech, #264); prázdné, když druh pevný
     * cíl nemá.
     *
     * @param  list<array<string, mixed>>  $scopes
     * @param  array<mixed>  $params
     * @return list<string>
     */
    public function targets(string $ruleKind, array $scopes, array $params = []): array
    {
        $kind = $this->kinds->find($ruleKind);
        if ($kind === null || $kind->stacks()) {
            return [];
        }

        return array_values(array_unique(array_map(
            fn (array $scope): string => implode('|', [$ruleKind, self::text($scope['scope_type'] ?? null), self::text($scope['scope_id'] ?? null), (string) AreaAgreements::topicOf($params)]),
            $scopes,
        )));
    }

    /**
     * Karta s odmítnutím, kvůli které se nabídka nemá opakovat; `null`, když nic nebrání. Zastaví ji jen to, že
     * všechny její cíle už řemeslník v lhůtě odmítl.
     *
     * @param  list<array<string, mixed>>  $scopes
     * @param  array<mixed>  $params  parametry nabízené dohody
     */
    public function refusing(string $ruleKind, array $scopes, array $params = []): ?Proposal
    {
        $targets = $this->targets($ruleKind, $scopes, $params);
        if ($targets === []) {
            return null;
        }
        $declined = [];
        foreach (self::cards(self::since())->get() as $card) {
            $offered = self::offered($card);
            foreach ($this->targets($offered['rule_kind'], $offered['scopes'], $offered['params']) as $target) {
                $declined[$target] ??= $card;
            }
        }

        return count(array_diff($targets, array_keys($declined))) === 0 ? $declined[$targets[0]] : null;
    }

    /**
     * Karta s odmítnutím z poslední lhůty, která se opírala o některý z `$addresses`, nebo `null` (#433): volná dohoda
     * cíl nemá ({@see self::targets()}), tak ji zastaví tytéž záznamy.
     *
     * @param  list<string>  $addresses
     */
    public function refusingEvidence(array $addresses): ?Proposal
    {
        if ($addresses === []) {
            return null;
        }

        return self::cards(self::since())->get()
            ->first(fn (Proposal $card): bool => array_intersect($addresses, array_filter((array) ($card->payload['evidence'] ?? []), is_string(...))) !== []);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
