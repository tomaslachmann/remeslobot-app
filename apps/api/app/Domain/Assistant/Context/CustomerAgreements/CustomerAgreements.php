<?php

namespace App\Domain\Assistant\Context\CustomerAgreements;

use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\People\Person;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTarget;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Volné dohody řemeslníka v tahu zákazníka (#1220, ADR 0044, návrh fáze v #1207 „U7“): věty, kterými se Bára
 * řídí i před zákazníkem, citované se zdrojem stejnou cestou jako tón ({@see ToneBrief}) a dohody ve složce
 * Hlídače ({@see DossierAgreements}). Dohody pro všechny zákazníky (rozsah firma) jdou do vrstvy 4 před scénář,
 * dohody jen pro tohoto zákazníka (jeho role, on sám, jeho otevřené zakázky) do vrstvy 5: prefix firmy tak zůstává
 * pro všechny zákazníky stejný. Každý řádek nese ID verze, o které se odpověď opře tvrzením `agreement`
 * (modul tvrzení v registru, jádro na něj neodkazuje). Zakázky jsou ty, které zákazník v tahu vidí ({@see CustomerJobs::open()}): zakázka
 * ke kontrole a její dohody tu nejsou. Skupiny rozsah nenabízí (`TODO(#260)`), proto je cíl bez nich jako ve
 * složce místnosti. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class CustomerAgreements
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CUSTOMER_HEADING = 'Dohody s řemeslníkem jen pro tohoto zákazníka, jeho roli nebo jeho zakázky '
        .'(platí vedle dohod pro všechny zákazníky; když si odporují, platí ta pro konkrétnější rozsah, na stejném rozsahu ta novější):';

    public function __construct(private RulesInEffect $rules, private CustomerJobs $jobs) {}

    /**
     * Bloky dohod pro tah zákazníka `$personId` k okamžiku `$at`: pro všechny zákazníky (vrstva 4) a jen pro tohoto
     * zákazníka (vrstva 5); `null`, když v bloku žádná neplatí. Dohody pro všechny se čtou jednou.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public function briefs(?string $personId, CarbonImmutable $at, Timezone $timezone): array
    {
        $everyone = $this->everyone($at);

        return [
            self::block(DossierAgreements::HEADING, $everyone, $timezone),
            self::block(self::CUSTOMER_HEADING, $this->onlyCustomer($personId, $at, $everyone), $timezone),
        ];
    }

    /**
     * Všechny volné dohody, které v tahu zákazníka `$personId` platí, nejdřív jen jeho: o tyhle se odpověď smí opřít.
     *
     * @return list<RuleInEffect>
     */
    public function inEffect(?string $personId, CarbonImmutable $at): array
    {
        $everyone = $this->everyone($at);

        return [...$this->onlyCustomer($personId, $at, $everyone), ...$everyone];
    }

    /** @return list<RuleInEffect> */
    private function everyone(CarbonImmutable $at): array
    {
        return $this->agreements(new RuleTarget, $at);
    }

    /**
     * Dohody, které platí pro zákazníka nebo jeho otevřenou zakázku a nejsou mezi `$everyone`; každá jednou.
     *
     * @param  list<RuleInEffect>  $everyone
     * @return list<RuleInEffect>
     */
    private function onlyCustomer(?string $personId, CarbonImmutable $at, array $everyone): array
    {
        $person = $personId === null || ! Str::isUuid($personId) ? null : Person::query()->with('roles')->find($personId);
        if ($person === null) {
            return [];
        }
        $roles = array_values($person->roles->map(fn (RoleAssignment $role) => $role->role)->all());
        $targets = [
            ...array_map(fn (array $job) => new RuleTarget($person->id, $job['id'], $roles), $this->jobs->open($person->id)),
            new RuleTarget($person->id, roles: $roles),
        ];
        $shared = array_map(fn (RuleInEffect $rule) => $rule->versionId, $everyone);
        $found = [];
        foreach ($targets as $target) {
            foreach ($this->agreements($target, $at) as $rule) {
                $found[(string) $rule->versionId] ??= $rule;
            }
        }

        return array_values(array_filter($found, fn (RuleInEffect $rule) => ! in_array($rule->versionId, $shared, true)));
    }

    /** @return list<RuleInEffect> */
    private function agreements(RuleTarget $target, CarbonImmutable $at): array
    {
        return array_values(array_filter(
            $this->rules->all(FreeKind::NAME, $target, $at),
            fn (RuleInEffect $rule) => $rule->source === RuleSource::Agreement,
        ));
    }

    /** @param  list<RuleInEffect>  $rules */
    private static function block(string $heading, array $rules, Timezone $timezone): ?string
    {
        return $rules === [] ? null : implode("\n", [$heading, ...array_map(fn (RuleInEffect $rule) => self::line($rule, $timezone), $rules)]);
    }

    private static function line(RuleInEffect $rule, Timezone $timezone): string
    {
        $since = $rule->validFrom === null ? '' : ', platí od '.IsoTimeRange::instantIn($rule->validFrom, $timezone);

        return "- id {$rule->versionId} ({$rule->source->label()}, rozsah {$rule->scopeType} {$rule->scopeId}{$since}): "
            .$rule->source->cite($rule->sentence, DossierAgreements::FOLLOW);
    }
}
