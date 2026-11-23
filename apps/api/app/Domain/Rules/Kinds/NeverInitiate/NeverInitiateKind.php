<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;

/**
 * Nikdy nezahajuj zprávu (ADR 0044, druh vynucený kódem). Parametr `forbids`: `true` = parťák
 * na rozsahu zprávu sám nezahájí, `false` = konkrétnější dohoda zákaz zruší („Novákovi piš“
 * proti firemnímu „nikdy nezahajuj“, #259); platí ta konkrétnější ({@see RulesInEffect}).
 * Bez dohody nic nezakazuje.
 *
 * Volitelný parametr `topic` (oblast zprávy z {@see MessageAreas}: `appointments`, `money`, `messages`) omezí
 * dohodu na zprávy té oblasti („Panu Novákovi sama nepiš o penězích“ = zákaz zahajovat
 * člověku zprávy v oblasti peněz); bez něj platí pro každou zahajovanou
 * zprávu. Která dohoda pro zprávu rozhodne, říká {@see NeverInitiateRules}; vynucuje ji zastavení zprávy podle
 * zákazníka (`CustomerStop`, kód `agreement_forbids`) při zařazení, převzetí i v pojistce myšlení.
 *
 * Cíl zprávy nese skupiny i zakázku, o které zpráva mluví (#260 b2): pojistka myšlení ji bere z ohniska tahu, převzetí
 * ze zprávy. TODO(#137): zpráva z myšlení zatím `job_id` nenese, takže zákaz na zakázce uzavřený až po zařazení ji při
 * převzetí nezastaví. TODO(#137): zařazení zakázku nezná, proto pojistka myšlení drží i zákaz bez zakázky a povolení
 * na zakázce (`forbids: false`) obecnější zákaz zatím neruší; cesta zápisu (b3, `propose_rule`) ho do té doby nesmí
 * nabízet (review #1426 S1). Zakladatel 22. 11. 2026: zákazy
 * různých oblastí na stejném rozsahu platí vedle sebe; `EXCLUDE` (`rule_versions_enforced_overlap`) i kontrola zápisu
 * proto porovnávají i oblast (`rule_version_topic()`).
 */
final readonly class NeverInitiateKind implements RuleKind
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
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, PersonScopeType::NAME, JobScopeType::NAME];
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

    public function fallback(): ?string
    {
        return null;
    }

    /** Na rozsahu platí jen jedna: konkrétnější dohoda firemní zákaz zruší („Novákovi piš“). */
    public function stacks(): bool
    {
        return false;
    }

    /** TODO(#260): text zatím nikdo nečte, do modelu půjde s katalogem vynucených druhů v `propose_rule`. */
    public function guide(): string
    {
        return 'Zákaz, abys na rozsahu sama zahajovala zprávy zákazníkům (forbids true), nebo jeho zrušení pro konkrétnější rozsah (forbids false); '
            .'volitelně jen v jedné oblasti (topic: '.implode(', ', array_map(fn (string $area) => "{$area} = zprávy {$this->areas->about($area)}", $this->areas->names())).').';
    }
}
