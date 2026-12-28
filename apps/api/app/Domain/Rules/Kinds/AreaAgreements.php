<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use Closure;

/**
 * Společná pravidla druhů vázaných na oblast ({@see MessageAreas}): „nikdy nezahajuj“ a samostatnost (#260, #1446).
 * Dohoda bez oblasti platí pro všechny oblasti. Na rozsahu platí v každé oblasti jedna dohoda (`EXCLUDE` nad
 * `rule_version_topic()`). Rozhoduje nejkonkrétnější vrstva, která o oblasti mluví; o úzké oblasti mluví i dohoda o širší,
 * do které patří ({@see MessageAreas::covering()}, zakladatel 25. 12. 2026: „Ano, platí i pro připomenutí (Doporučeno)“),
 * takže na témž rozsahu platí poslední slovo řemeslníka ({@see self::onTopics()}, #56).
 */
final class AreaAgreements
{
    /**
     * Oblast dohody, `null` bez oblasti. Uložený tvar je `topic` (v SQL `rule_version_topic()`). Druh, který ji z věty
     * bere pod jiným jménem (samostatnost `area`, komunikace `about`; jméno `topic` nese „nikdy nezahajuj“), ji tak čte i před ověřením.
     *
     * @param  array<mixed>  $params
     */
    public static function topicOf(array $params): ?string
    {
        $topic = $params['topic'] ?? $params['area'] ?? $params['about'] ?? null;

        return is_string($topic) ? $topic : null;
    }

    /**
     * Z vrstev ({@see RulesInEffect::layered()}) první dohoda, která mluví o oblasti `$topic`: bez oblasti, nebo s touto
     * oblastí. Konkrétnější dohoda jiné oblasti obecnější dohodu nezruší.
     *
     * @param  list<RuleInEffect>  $layers
     */
    public static function onTopic(array $layers, string $topic): ?RuleInEffect
    {
        return self::onTopics($layers, [$topic]);
    }

    /**
     * Totéž pro zprávu, o které mluví víc oblastí `$topics` ({@see MessageAreas::covering()}): první dohoda z vrstev, která
     * mluví o kterékoli z nich. Na témž rozsahu tak platí poslední slovo řemeslníka, ať je o užší, nebo o širší oblasti
     * („o penězích nepiš, ale nabídky připomínej“ připomenutí pustí, pozdější „o penězích nepiš“ ho zase zastaví).
     *
     * @param  list<RuleInEffect>  $layers
     * @param  non-empty-list<string>  $topics
     */
    public static function onTopics(array $layers, array $topics): ?RuleInEffect
    {
        return array_find($layers, fn (RuleInEffect $rule): bool => array_any($topics, fn (string $topic): bool => self::overlap(self::topicOf($rule->params), $topic)));
    }

    /**
     * Jediná definice, mezi kterými dohodami z vrstev `$layers` se rozhoduje o úkonu oblasti `$area` s tématem `$topic`
     * (vlastní zpráva), pro každý druh vázaný na oblast (samostatnost, komunikace; ADR 0051). Bez tématu (šablona) je to
     * dohoda o oblasti úkonu.
     *
     * - Téma je `$area` nebo je uvnitř ní (potvrzení přijetí ve zprávách): nejkonkrétnější dohoda o tématu (zakladatel
     *   25. 12. 2026: „Platí nejkonkrétnější dohoda“). Totéž platí uvnitř tématu: nabídky v penězích.
     * - Téma je jinde (zprávy a termíny): dohody se kříží, konkrétnější není žádná a rozhoduje se mezi dohodou o tématu
     *   a dohodou o `$area`. Bez dohody o `$area` žádná, ať o tématu platí cokoli; bez dohody o tématu dohoda o `$area`.
     * - Dohoda „ve všem“ se s dohodou o `$area` nekříží, je jen obecnější: o tématu mluví jen proto, že mluví o všem, a
     *   dohoda o `$area` je přesnější (zakladatel 27. 12. 2026 k „ve všem se ptej“ a „zprávy piš sama“ u zprávy o
     *   penězích: „Zprávy piš sama (Recommended)“). Obráceně to neplatí: dohoda o tématu, které určil model, dohodu „ve
     *   všem“ o `$area` nepřebije (ADR 0051, invariant 3).
     *
     * @param  list<RuleInEffect>  $layers
     * @return list<RuleInEffect> dohoda o tématu a dohoda o oblasti úkonu; jedna, když se nekříží; žádná bez dohody
     */
    private static function weighed(array $layers, string $area, ?string $topic, MessageAreas $areas): array
    {
        if (! self::crosses($area, $topic, $areas)) {
            $rule = self::onTopics($layers, $areas->covering($topic ?? $area));

            return $rule === null ? [] : [$rule];
        }
        $own = self::onTopics($layers, $areas->covering($area));
        $spoken = self::onTopics($layers, $areas->covering((string) $topic));
        if ($own === null) {
            return [];
        }

        return $spoken === null || $spoken === $own || self::topicOf($spoken->params) === null ? [$own] : [$spoken, $own];
    }

    /**
     * Která dohoda z vrstev `$layers` o úkonu rozhoduje ({@see self::weighed()}): kde se dvě kříží, vybere `$prevails`
     * (samostatnost přísnější, komunikace hlasitější).
     *
     * @param  list<RuleInEffect>  $layers
     * @param  Closure(RuleInEffect, RuleInEffect): RuleInEffect  $prevails  dohoda o tématu a dohoda o oblasti úkonu
     */
    public static function governing(array $layers, string $area, ?string $topic, MessageAreas $areas, Closure $prevails): ?RuleInEffect
    {
        $weighed = self::weighed($layers, $area, $topic, $areas);

        return count($weighed) > 1 ? $prevails(...$weighed) : ($weighed[0] ?? null);
    }

    /** Je téma `$topic` mimo oblast úkonu `$area`: není to ona ani její část ({@see MessageAreas::covering()})? */
    public static function crosses(string $area, ?string $topic, MessageAreas $areas): bool
    {
        return $topic !== null && ! in_array($area, $areas->covering($topic), true);
    }

    /** Mluví dvě oblasti o téže věci? Dohoda bez oblasti mluví o všech. */
    public static function overlap(?string $one, ?string $other): bool
    {
        return $one === null || $other === null || $one === $other;
    }

    /**
     * Stejná oblast (i obě bez oblasti) se nahrazuje. Nová dohoda bez oblasti, která starší dohodě s oblastí dává
     * jinou hodnotu parametru `$value`, jí odporuje; stejně nová dohoda o širší oblasti, do které oblast starší patří:
     * „u peněz se ptej“ ukončí dřívější „nabídky připomínej sama“ (#56). Ostatní platí vedle sebe.
     *
     * @param  array<mixed>  $new
     * @param  array<mixed>  $old
     */
    public static function relation(array $new, array $old, string $value, MessageAreas $areas): ?AgreementRelation
    {
        $topic = self::topicOf($new);
        $older = self::topicOf($old);
        if ($topic === $older) {
            return AgreementRelation::Replaces;
        }

        return ($topic === null || ($older !== null && in_array($topic, $areas->covering($older), true))) && ($new[$value] ?? null) !== ($old[$value] ?? null) ? AgreementRelation::Contradicts : null;
    }

    /**
     * Oblasti, o jejichž dohodách nová dohoda o oblasti `$topic` něco mění: ona sama, širší, do které patří, a užší, které
     * patří do ní. Dohoda bez oblasti mění všechny (`null`).
     *
     * @return list<?string>
     */
    public static function related(?string $topic, MessageAreas $areas): array
    {
        return $topic === null ? [null] : array_values(array_filter($areas->names(), fn (string $area): bool => in_array($topic, $areas->covering($area), true) || in_array($area, $areas->covering($topic), true)));
    }

    /**
     * Platí nebo čeká mezi `$agreements` ({@see ChangesNothing::unchanged()}) dohoda, kterou by nová dohoda v oblasti
     * `$topic` na rozsahu konkrétnosti `$specificity` měnila? Tedy dohoda, která splní `$matches`, o téže oblasti, na
     * rozsahu stejně konkrétním nebo obecnějším. Konkrétnější rozsah by i tak rozhodl sám.
     *
     * @param  list<array{params: array<array-key, mixed>, specificity: int}>  $agreements
     * @param  Closure(array<array-key, mixed>): bool  $matches
     */
    public static function anyChanged(array $agreements, ?string $topic, int $specificity, Closure $matches): bool
    {
        foreach ($agreements as $agreement) {
            if ($matches($agreement['params']) && $agreement['specificity'] <= $specificity && self::overlap($topic, self::topicOf($agreement['params']))) {
                return true;
            }
        }

        return false;
    }
}
