<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Actions\Rejection;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeType;
use LogicException;

/**
 * Nikdy nezahajuj zprávu (ADR 0044, druh vynucený kódem). Parametr `forbids`: `true` = parťák
 * na rozsahu zprávu sám nezahájí, `false` = konkrétnější dohoda zákaz zruší („Novákovi piš“
 * proti firemnímu „nikdy nezahajuj“, #259); platí ta konkrétnější ({@see RulesInEffect}).
 * Bez dohody nic nezakazuje. Kanonickou větu skládá kód z parametrů ({@see self::sentence()}, #260 b3): řemeslník
 * nepotvrdí jinou větu, než podle jaké dohoda zprávy drží.
 *
 * Volitelný parametr `topic` (oblast zprávy z {@see MessageAreas}: `appointments`, `money`, `messages`) omezí
 * dohodu na zprávy té oblasti („Panu Novákovi sama nepiš o penězích“ = zákaz zahajovat
 * člověku zprávy v oblasti peněz); bez něj platí pro každou zahajovanou
 * zprávu. Která dohoda pro zprávu rozhodne, říká {@see NeverInitiateRules}; vynucuje ji zastavení zprávy podle
 * zákazníka (`CustomerStop`, kód `agreement_forbids`) při zařazení, převzetí i v pojistce myšlení.
 *
 * Cíl zprávy nese skupiny i zakázku, o které zpráva mluví (#260 b2): pojistka myšlení ji bere z ohniska tahu, zařazení
 * a převzetí ze zprávy (`room_messages.job_id`, #137), takže zpráva z myšlení nad zakázkou se drží zákazu i povolení té
 * zakázky všude stejně. Zakladatel 22. 11. 2026: zákazy
 * různých oblastí na stejném rozsahu platí vedle sebe; `EXCLUDE` (`rule_versions_enforced_overlap`) i kontrola zápisu
 * proto porovnávají i oblast (`rule_version_topic()`). Nová dohoda proto nahrazuje jen dohodu své oblasti; dohodu bez
 * oblasti, která starší dohodě s oblastí odporuje („Novákovi piš“ proti „o penězích nepiš“), Bára ukáže a smí ji
 * nahradit ({@see self::relation()}, review #1431 S1).
 */
final readonly class NeverInitiateKind implements ChangesNothing, ParamsFromSentence
{
    public const string NAME = 'never_initiate';

    public function __construct(private MessageAreas $areas) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function enforced(): bool
    {
        return true;
    }

    public function scopeTypes(): array
    {
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, Person::ENTITY, Job::ENTITY];
    }

    public function params(array $params): array
    {
        $keys = array_keys($params);
        sort($keys);
        $topic = $params['topic'] ?? null;
        $areas = $this->areas->names();
        if (! in_array($keys, [['forbids'], ['forbids', 'topic']], true) || ! is_bool($params['forbids']) || ($topic !== null && ! in_array($topic, $areas, true))) {
            throw new Rejection('invalid_rule_params', 'Dohoda „nikdy nezahajuj“ potřebuje `forbids` (ano/ne) a volitelně `topic` ('.implode(', ', $areas).').');
        }

        return $topic === null ? ['forbids' => $params['forbids']] : ['forbids' => $params['forbids'], 'topic' => $topic];
    }

    public function paramsSchema(): array
    {
        return [
            'forbids' => ['type' => 'boolean', 'description' => 'never_initiate: true = sama zprávy nezahajuješ, false = zrušení zákazu pro konkrétnější rozsah („Novákovi piš“) nebo užší oblast („o penězích nepiš, ale nabídky připomínej“).'],
            'topic' => ['type' => 'string', 'enum' => $this->areas->names(), 'description' => 'never_initiate: jen zprávy jedné oblasti; když věta oblast neříká, vynech.'],
        ];
    }

    /**
     * Kanonická věta z ověřených parametrů (#260 b3): „Sama nezahajuj zprávy o penězích.“ (oblast ji může mít vlastní,
     * {@see MessageAreas::banSentence()}), „Zákaz zahajovat zprávy tu
     * neplatí.“ (`forbids: false` zákaz jen ruší, nic nepovoluje; zakladatel 23. 11. 2026). Pro koho dohoda platí, říká
     * karta a výpis rozsahem, ne věta. Skládá se jen při zápisu po {@see self::params()}, čtení bere uloženou větu, takže
     * oblast mimo seznam sem nedojde.
     */
    public function sentence(array $params): string
    {
        $topic = AreaAgreements::topicOf($params);
        if ($topic === null) {
            return ($params['forbids'] ?? null) === false ? 'Zákaz zahajovat zprávy tu neplatí.' : 'Sama nezahajuj zprávy.';
        }
        $unknown = fn (): never => throw new LogicException("Oblast {$topic} není v seznamu.");

        return ($params['forbids'] ?? null) === false
            ? 'Zákaz zahajovat zprávy '.($this->areas->about($topic) ?? $unknown()).' tu neplatí.'
            : $this->areas->banSentence($topic) ?? $unknown();
    }

    public function fallback(): ?string
    {
        return null;
    }

    /**
     * Na rozsahu platí v každé oblasti jen jedna (zákazy různých oblastí vedle sebe, {@see self::relation()});
     * konkrétnější dohoda firemní zákaz zruší („Novákovi piš“).
     */
    public function stacks(): bool
    {
        return false;
    }

    /** Popis druhu v katalogu `propose_rule` (#260 b3). TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string
    {
        return 'Zákaz, abys na rozsahu sama zahajovala zprávy zákazníkům (forbids true), nebo jeho zrušení pro konkrétnější rozsah nebo užší oblast (forbids false); '
            .'volitelně jen v jedné oblasti (topic: '.implode(', ', array_map(fn (string $area) => "{$area} = zprávy {$this->areas->about($area)}", $this->areas->names())).'). '
            .'Odpovědí na zprávy zákazníků se netýká.';
    }

    /**
     * TODO(#137): zakázku nese zpráva o jejím záznamu (termín, faktura, nabídka, dokument) a zpráva z myšlení nad ní. Vlastní text bez
     * záznamu z rozhovoru s řemeslníkem nebo z myšlení nad místností ji nenese, u něj by povolení na zakázce obecnější zákaz
     * nezrušilo; do té doby ho z věty nenabízí.
     */
    public function unproposable(array $params, ScopeType $scope): ?string
    {
        return $scope->name() === Job::ENTITY && ($params['forbids'] ?? null) === false
            ? 'zrušení zákazu jen pro jednu zakázku zatím neumím, zákaz na člověku nebo celé firmě by platil dál. Řekni to řemeslníkovi.'
            : null;
    }

    /**
     * Stejná oblast (i obě bez oblasti) se nahrazuje. Nová dohoda bez oblasti, která starší dohodě s oblastí odporuje
     * (`forbids` opačně), jí odporuje, a stejně nová dohoda o širší oblasti, do které oblast starší patří: nový zákaz
     * o penězích ukončí dřívější „nabídky připomínej“, karta ho řekne (#56). Ostatní platí vedle sebe (zakladatel
     * 22. 11. 2026: „Ano, vedle sebe“).
     */
    public function relation(array $new, array $old): ?AgreementRelation
    {
        return AreaAgreements::relation($new, $old, 'forbids', $this->areas);
    }

    /**
     * Zrušení zákazu (`forbids: false`) nic nezmění, když žádný zákaz téže oblasti (u zrušení bez oblasti jakékoli)
     * ani bez oblasti neplatí ani nečeká na kartě na rozsahu stejně konkrétním nebo obecnějším. Zákaz na konkrétnějším
     * rozsahu (člověk proti firmě) by i tak rozhodl on ({@see NeverInitiateRules}, nejkonkrétnější vrstva). Živé
     * ověření 5. 12. 2026, review #1783.
     */
    public function unchanged(array $params, int $specificity, array $agreements): ?string
    {
        if (($params['forbids'] ?? null) !== false) {
            return null;
        }
        $ban = fn (array $params) => ($params['forbids'] ?? null) === true;

        // Zrušení v úzké oblasti ruší i zákaz oblasti, do které patří, a zrušení v širší i zákaz užší (#56).
        return array_any(AreaAgreements::related(AreaAgreements::topicOf($params), $this->areas), fn (?string $area) => AreaAgreements::anyChanged($agreements, $area, $specificity, $ban)) ? null : 'žádný zákaz, který by se tím rušil, pro ten rozsah neplatí ani nečeká na kartě';
    }
}
