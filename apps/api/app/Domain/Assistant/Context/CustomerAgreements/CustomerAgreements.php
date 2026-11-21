<?php

namespace App\Domain\Assistant\Context\CustomerAgreements;

use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Agreement\AgreementClaim;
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
 * Hlídače ({@see DossierAgreements}). Dohody pro všechny zákazníky (rozsah firma) jdou do vrstvy 4 za scénář,
 * dohody jen pro tohoto zákazníka (jeho role, on sám, jeho otevřené zakázky) do vrstvy 5: prefix firmy tak zůstává
 * pro všechny zákazníky stejný. Každý řádek nese ID verze, o které se odpověď opře tvrzením `agreement`
 * ({@see AgreementClaim}). Zakázky jsou ty, které zákazník v tahu vidí ({@see CustomerJobs::open()}): zakázka
 * ke kontrole a její dohody tu nejsou. Skupiny rozsah nenabízí (`TODO(#260)`), proto je cíl bez nich jako ve
 * složce místnosti. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class CustomerAgreements
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CUSTOMER_HEADING = 'Dohody s řemeslníkem jen pro tohoto zákazníka, jeho roli nebo jeho zakázky '
        .'(platí vedle dohod pro všechny zákazníky; když si odporují, platí ta pro konkrétnější rozsah, na stejném rozsahu ta novější):';

    public function __construct(private RulesInEffect $rules, private CustomerJobs $jobs) {}

    /** Vrstva 4: dohody pro všechny zákazníky k okamžiku `$at`; `null`, když žádná neplatí. */
    public function forEveryone(CarbonImmutable $at, Timezone $timezone): ?string
    {
        return self::block(DossierAgreements::HEADING, $this->everyone($at), $timezone);
    }

    /** Vrstva 5: dohody jen pro zákazníka `$personId`; `null` bez člověka, nebo když žádná neplatí. */
    public function forCustomer(?string $personId, CarbonImmutable $at, Timezone $timezone): ?string
    {
        return self::block(self::CUSTOMER_HEADING, $this->onlyCustomer($personId, $at), $timezone);
    }

    /**
     * Všechny volné dohody, které v tahu zákazníka `$personId` platí, nejdřív jen jeho: o tyhle se odpověď smí opřít.
     *
     * @return list<RuleInEffect>
     */
    public function inEffect(?string $personId, CarbonImmutable $at): array
    {
        return [...$this->onlyCustomer($personId, $at), ...$this->everyone($at)];
    }

    /** @return list<RuleInEffect> */
    private function everyone(CarbonImmutable $at): array
    {
        return $this->agreements(new RuleTarget, $at);
    }

    /**
     * Dohody, které platí pro zákazníka nebo jeho otevřenou zakázku a nejsou pro všechny; každá jednou.
     *
     * @return list<RuleInEffect>
     */
    private function onlyCustomer(?string $personId, CarbonImmutable $at): array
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
        $everyone = array_map(fn (RuleInEffect $rule) => $rule->versionId, $this->everyone($at));
        $found = [];
        foreach ($targets as $target) {
            foreach ($this->agreements($target, $at) as $rule) {
                $found[(string) $rule->versionId] ??= $rule;
            }
        }

        return array_values(array_filter($found, fn (RuleInEffect $rule) => ! in_array($rule->versionId, $everyone, true)));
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
