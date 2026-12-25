<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Proposals\CitedAgreements;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTarget;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Dohody s řemeslníkem, které pro subjekt platí (ADR 0044, Dohody): věty, kterými se Bára řídí. Nejsou
 * to data o subjektu, proto stojí mimo datovou část složky, citované se zdrojem stejnou cestou jako
 * tón ({@see ToneBrief}, {@see RuleSource::cite()}): „dohoda řemeslníka“ a pokyn, co z ní plyne.
 * Volných dohod platí víc najednou a jsou tu všechny ({@see RulesInEffect::all()}, #261), u ostatních
 * druhů jen ta nejkonkrétnější. Řádky jdou od nejkonkrétnějšího rozsahu a každý nese, od kdy platí:
 * u rozporu platí konkrétnější rozsah, na stejném rozsahu novější (ADR 0044, review #1262). Řádek nese ID verze jako
 * v tahu zákazníka: krok z myšlení podle dohody na ni odkáže (`agreement_id`, #1219). Výchozí věty druhů bez dohody tu nejsou. Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final readonly class DossierAgreements implements CitedAgreements
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string HEADING = 'Dohody s řemeslníkem, které tu platí (řiď se jimi; když si dvě odporují, platí ta pro konkrétnější rozsah '
        .'(zakázka, člověk, role, firma), na stejném rozsahu ta novější):';

    /** Pokyn za dohodou: věta je řemeslníkova, Bára z ní potřebuje vědět, co má dělat sama (review #449). */
    public const string FOLLOW = 'Řiď se tím, jak to řemeslník chce.';

    public function __construct(private RulesInEffect $rules, private RuleKinds $kinds) {}

    /**
     * Blok dohod pro `$target` k okamžiku `$at`, začátky platnosti v pásmu firmy; `null`, když žádná dohoda neplatí.
     *
     * @param  list<string>|null  $kinds  jen dohody těchto druhů ({@see self::inEffect()}); `null` = všech, které nevynucuje kód
     */
    public function of(RuleTarget $target, CarbonImmutable $at, Timezone $timezone, ?array $kinds = null): ?string
    {
        $agreements = $this->inEffect($target, $at, $kinds);
        if ($agreements === []) {
            return null;
        }

        return implode("\n", [self::HEADING, ...array_map(
            fn (RuleInEffect $rule) => "- id {$rule->versionId} (".$rule->source->label().', rozsah '.$rule->scopeType.self::since($rule, $timezone).'): '
                .$rule->source->cite($rule->sentence, self::FOLLOW),
            $agreements,
        )]);
    }

    /**
     * Dohody řemeslníka (ne výchozí věty druhů), které pro `$target` k okamžiku `$at` platí: jediný výběr dohod pro
     * složku, tah zákazníka i nástroje. `$kinds` je výběr podle druhu (třeba jen volné dohody bez výchozích dohod
     * firmy), ne podle obsahu; `null` = všechny druhy, které nevynucuje kód
     * ({@see RuleKind::enforced()}): co drží brána, fronta nebo plánovač, není pokyn pro model, jinak se ptá textem místo
     * toho, aby úkon udělal nástrojem (#56; zakladatel 25. 12. 2026: „Dohody musi vsude fungovat stejne i hlidac,
     * nebudeme lepit use case kód takto“). Povolení a zákazy dostane model spočítané (`AutonomyRules::forModel()`),
     * okno zpráv s časem složky ({@see DossierClock}).
     *
     * @param  list<string>|null  $kinds
     * @return list<RuleInEffect>
     */
    public function inEffect(RuleTarget $target, CarbonImmutable $at, ?array $kinds = null): array
    {
        $kinds ??= array_values(array_map(fn (RuleKind $kind) => $kind->name(), array_filter($this->kinds->all(), fn (RuleKind $kind) => ! $kind->enforced())));

        return array_values(array_filter(
            array_merge(...array_map(fn (string $kind) => $this->rules->all($kind, $target, $at), $kinds)),
            fn (RuleInEffect $rule) => $rule->source === RuleSource::Agreement,
        ));
    }

    /**
     * Odkaz kroku na dohodu (#1219): jen dohoda, kterou Bára ve složce `$subject` dostává ({@see self::inEffect()} pro cíl
     * složky, teď). `$subject` je subjekt složky tahu, nebo subjekt karty, jehož složka je složka podnětu; subjekt bez
     * složky (rozhovor řemeslníka) odkaz nemá.
     */
    public function cited(SubjectRef $subject, string $versionId): ?RuleInEffect
    {
        if (! Str::isUuid($versionId)) {
            return null;
        }
        $folder = app(DossierSubjects::class)->find($subject->type) === null
            ? app(ProposalSubjects::class)->find($subject->type)?->cueSubject($subject->id)
            : $subject;
        $dossier = $folder === null ? null : app(DossierSubjects::class)->find($folder->type);
        if ($folder === null || $dossier === null) {
            return null;
        }
        try {
            $rules = $this->inEffect($dossier->focus($folder->id)['rule_target'], CarbonImmutable::now());
        } catch (ModelNotFoundException) {
            return null;
        }

        return array_values(array_filter($rules, fn (RuleInEffect $rule) => $rule->versionId === strtolower($versionId)))[0] ?? null;
    }

    private static function since(RuleInEffect $rule, Timezone $timezone): string
    {
        return $rule->validFrom === null ? '' : ', platí od '.IsoTimeRange::instantIn($rule->validFrom, $timezone);
    }
}
