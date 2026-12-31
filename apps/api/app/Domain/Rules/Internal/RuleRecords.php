<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Events\RuleAgreed;
use App\Domain\Rules\Events\RuleEnded;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\FollowsAgreementChange;
use App\Domain\Rules\Kinds\LocksBeforeAgreement;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Rule;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Zápisy dohod: nová dohoda s první verzí, nahrazení verze a ukončení dohody bez náhrady. Pořadí zámků je u všech zápisů stejné: zámek druhu,
 * zámek rozsahu, teprve potom čas zápisu a zámky řádků (review #1431 kolo 3 L1); jinak by souběžný zápis mohl dostat
 * čas před verzí, kterou pak ukončuje, nebo by se dva zápisy zablokovaly navzájem. Zápisy na stejném druhu a rozsahu
 * jdou za sebou (zámek rozsahu), takže kontrola vynucené dohody na stejné úrovni vidí i souběžnou;
 * `EXCLUDE` v databázi je pojistka ({@see RuleConflicts}). Druh, jehož dohodu kód čte pod vlastním zámkem ({@see LocksBeforeAgreement}),
 * si ho vezme před řádkem a zámkem rozsahu té dohody. Každý zápis zaznamená `rule.agreed`, ukončení `rule.ended`
 * a druh, podle jehož dohody už něco čeká ({@see FollowsAgreementChange}), se o změně dozví v téže transakci.
 */
final class RuleRecords
{
    /**
     * `$ends` jsou ID odporujících verzí, které ukončení slíbila karta ({@see self::endContradicted()}); `null` = zápis bez karty.
     *
     * @param  list<string>|null  $ends
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `rule_conflict`, `rule_contradicted_changed`
     */
    public static function agree(ActionContext $context, RuleDraft $draft, ?array $ends = null): array
    {
        RuleLocks::kind($context, $draft->kind);
        RuleLocks::scope($context, $draft->kind->name(), $draft->scopeType, $draft->scopeId);
        $now = CarbonImmutable::now();
        RuleConflicts::refuse($draft, $now, null);
        self::endContradicted($context, $draft, null, $now, $ends);

        $rule = Rule::query()->create(['state' => RuleState::Active, 'version' => 1]);

        return self::insert($context, $rule, $draft, $now, null);
    }

    /**
     * Nahradí platnou verzi na stejné úrovni rozsahu: ukončí její platnost a založí novou verzi
     * téže dohody, která na ni odkazuje. Jen verzi stejného druhu na stejném rozsahu: jinak by
     * třeba dohoda o tónu tiše ukončila vynucený zákaz.
     *
     * @param  list<string>|null  $ends  jako u {@see self::agree()}
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `rule_version_not_current`, `supersede_other_kind`, `supersede_other_scope`, `supersede_unrelated`, `rule_conflict`, `rule_contradicted_changed`
     */
    public static function supersede(ActionContext $context, RuleDraft $draft, string $supersededId, ?array $ends = null): array
    {
        RuleLocks::kind($context, $draft->kind);
        RuleLocks::scope($context, $draft->kind->name(), $draft->scopeType, $draft->scopeId);
        $now = CarbonImmutable::now();
        $old = AggregateLookup::find(RuleVersion::class, $supersededId);
        $rule = LockedAggregate::find(Rule::class, $old->rule_id);

        if ($rule->state !== RuleState::Active || ! self::open($old->id)) {
            throw new Rejection('rule_version_not_current', 'Tahle verze dohody už neplatí.');
        }
        if ($old->kind !== $draft->kind->name()) {
            throw new Rejection('supersede_other_kind', 'Nahradit jde jen dohodu stejného druhu.');
        }
        if ($old->scope_type !== $draft->scopeType || $old->scope_id !== $draft->scopeId) {
            throw new Rejection('supersede_other_scope', 'Nahradit jde jen dohodu na stejné úrovni.');
        }
        AgreementRelation::requireReplaces($draft->kind, $draft->params, self::paramsOf($old));
        RuleConflicts::refuse($draft, $now, $old->id);
        self::endContradicted($context, $draft, $old->id, $now, $ends);

        return self::replace($context, $rule, $old, $draft, $now);
    }

    /**
     * Zapíše najednou dohody jedné karty, jak je pod {@see RuleLocks::all()} složil {@see AgreementPreview}: řekl, kterou
     * verzi která nahradí a které skončí, a tady se už nic nedomýšlí. Mezi sebou se nenahrazují ani neukončují.
     *
     * @param  list<AgreeRule>  $rules
     * @return list<string> ID verzí
     *
     * @throws Rejection `signature_required`
     */
    public static function agreeTogether(ActionContext $context, array $rules): array
    {
        $now = CarbonImmutable::now();
        foreach (array_unique(array_merge(...array_map(fn (AgreeRule $rule): array => $rule->ends ?? [], $rules))) as $ended) {
            $version = AggregateLookup::find(RuleVersion::class, $ended);
            self::close($context, LockedAggregate::find(Rule::class, $version->rule_id), $version, $now);
        }

        return array_map(function (AgreeRule $rule) use ($context, $now): string {
            // Podpis karty patří dohodě, která ho chce: ostatním by dal i to, co karta neřekla (podepsané „nedávej vědět“ mlčí i o penězích).
            $draft = RuleDraft::from($rule, $context->companyId(), $rule->needsSignature() ? $context->signedBy : null);
            if ($rule->supersedes === null) {
                return self::insert($context, Rule::query()->create(['state' => RuleState::Active, 'version' => 1]), $draft, $now, null)['rule_version_id'];
            }
            $old = AggregateLookup::find(RuleVersion::class, $rule->supersedes);

            return self::replace($context, LockedAggregate::find(Rule::class, $old->rule_id), $old, $draft, $now)['rule_version_id'];
        }, $rules);
    }

    /**
     * Přesune platnou verzi na jiný rozsah (sloučení lidí, #1111): ukončí ji a založí novou verzi téže
     * dohody s rozsahem z `$draft`. Verze zůstávají neměnné. Platí-li na cílovém rozsahu vynucená
     * dohoda stejného druhu se stejnými parametry, verze se jen ukončí a platí ta cílová. S jinými
     * parametry je to `merge_rule_conflict` a transakce akce se celá vrátí; `EXCLUDE` je pojistka. Dohoda sloučeného,
     * jejíž verze se jen ukončí, skončí celá ({@see self::close()}). Odmítnutí nabídne i ukončení jedné z dohod (Bára ho
     * navrhne nástrojem `end_rule`, #1616). Odporující dohody
     * ({@see AgreementRelation::Contradicts}) sloučení neukončí: platí obě a rozhoduje novější (review #1431 kolo 3 L2).
     *
     * @throws Rejection `rule_version_not_current`, `merge_rule_conflict`
     */
    public static function move(ActionContext $context, RuleVersion $old, RuleDraft $draft): void
    {
        RuleLocks::scope($context, $draft->kind->name(), $draft->scopeType, $draft->scopeId);
        $now = CarbonImmutable::now();
        $rule = LockedAggregate::find(Rule::class, $old->rule_id);

        if ($rule->state !== RuleState::Active || ! self::open($old->id)) {
            throw new Rejection('rule_version_not_current', 'Dohoda jednoho z lidí se mezitím změnila.');
        }
        $conflicting = RuleConflicts::existing($draft, $now, null)?->selectRaw('params = ?::jsonb as same', [$old->params])->first();
        if ($conflicting === null) {
            self::replace($context, $rule, $old, $draft, $now);

            return;
        }
        if ($conflicting->same !== true) {
            throw new Rejection('merge_rule_conflict', 'Oba mají vlastní dohodu stejného druhu s jiným nastavením. Sloučit je jde, až budou dohody stejné, nebo zůstane jen jedna z nich.', ['kind' => $old->kind]);
        }
        self::close($context, $rule, $old, $now);
    }

    /**
     * Ukončí dohodu bez náhrady (#1616): platná verze `$versionId` dostane konec `valid_during`, dohoda přejde do
     * `$state` (`ended`, u samovypnutí `disabled_auto`, #1219) a přestane platit všude, kde se dohody čtou ({@see RulesInEffect}). ID verze je očekávaná verze jako
     * `supersedes` u nahrazení: mezitím nahrazená nebo jinak ukončená verze je konflikt a nic se nezapíše. Zámky
     * jako zápis (druh, rozsah, řádek), ať ukončení nemění platné okno mimo zámek čtenářů druhu.
     *
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `rule_already_ended`, `rule_version_not_current`
     */
    public static function terminate(ActionContext $context, string $versionId, RuleState $state = RuleState::Ended): array
    {
        $old = AggregateLookup::find(RuleVersion::class, $versionId);
        $kind = app(RuleKinds::class)->get($old->kind);
        RuleLocks::kind($context, $kind);
        RuleLocks::scope($context, $kind->name(), $old->scope_type, $old->scope_id);
        $now = CarbonImmutable::now();
        $rule = LockedAggregate::find(Rule::class, $old->rule_id);

        // Skončená i samovypnutá dohoda (`disabled_auto`, #1219) už neplatí, nezměnila se.
        if ($rule->state !== RuleState::Active) {
            throw new Rejection('rule_already_ended', 'Tahle dohoda už skončila.');
        }
        if (! self::open($old->id)) {
            throw new Rejection('rule_version_not_current', 'Tahle verze dohody už neplatí, mezitím se změnila.');
        }
        self::close($context, $rule, $old, $now, $state);

        return ['rule_id' => $rule->id, 'rule_version_id' => $old->id, 'version' => $rule->version];
    }

    /** Ukončí dohodu celou: její platná verze skončí, stav `$state`, událost `rule.ended`. */
    private static function close(ActionContext $context, Rule $rule, RuleVersion $old, CarbonImmutable $now, RuleState $state = RuleState::Ended): void
    {
        self::end($rule, $old, $now);
        $rule->update(['state' => $state]);
        $context->record(RuleEnded::class, $rule->id, ['rule_version_id' => $old->id, 'kind' => $old->kind, 'scope_type' => $old->scope_type]);
        self::changed($context, app(RuleKinds::class)->get($old->kind));
    }

    /**
     * Platné verze téhož druhu na rozsahu `$draft` kromě nahrazované `$superseded`, kterým nová odporuje
     * ({@see AgreementRelation::Contradicts}): karta je ukázala podle náhledu ({@see AgreementPreview}) a zápis je ukončí (review #1431 kolo 2 S1). Ve firmě z kontextu.
     *
     * @return list<RuleVersion>
     */
    private static function contradicted(RuleDraft $draft, ?string $superseded): array
    {
        return array_values(RuleVersion::query()
            ->where('kind', $draft->kind->name())->where('scope_type', $draft->scopeType)->where('scope_id', $draft->scopeId)
            ->whereRaw('upper_inf(valid_during)')
            ->when($superseded !== null, fn ($query) => $query->where('id', '<>', strtolower((string) $superseded)))
            ->orderByRaw('lower(valid_during)')->get()
            ->filter(fn (RuleVersion $version) => AgreementRelation::between($draft->kind, $draft->params, self::paramsOf($version)) === AgreementRelation::Contradicts)
            ->all());
    }

    /**
     * Ukončí odporující verze pod zámkem rozsahu; seznam spočítá znovu, nepřebírá ho z karty. Najde-li verzi, kterou
     * karta (`$ends`) nejmenovala, zápis odmítne: řemeslník by souhlasil s něčím, co na kartě nebylo (review #1431
     * kolo 3 S1). Verze, která mezitím skončila sama, nevadí. Odporující dohoda končí celá ({@see self::close()}).
     *
     * @param  list<string>|null  $ends
     *
     * @throws Rejection `rule_contradicted_changed`
     */
    private static function endContradicted(ActionContext $context, RuleDraft $draft, ?string $superseded, CarbonImmutable $now, ?array $ends): void
    {
        $contradicted = self::contradicted($draft, $superseded);
        if ($ends !== null && array_diff(array_map(fn (RuleVersion $version) => $version->id, $contradicted), array_map(strtolower(...), $ends)) !== []) {
            throw new Rejection('rule_contradicted_changed', 'Mezitím se dohody změnily a tahle by ukončila i dohodu, kterou karta neříká.');
        }
        foreach ($contradicted as $version) {
            self::close($context, LockedAggregate::find(Rule::class, $version->rule_id), $version, $now);
        }
    }

    /** @return array<string, mixed> */
    private static function paramsOf(RuleVersion $version): array
    {
        /** @var array<string, mixed> $params */
        $params = json_decode($version->params, true, flags: JSON_THROW_ON_ERROR);

        return $params;
    }

    /**
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `signature_required`
     */
    private static function replace(ActionContext $context, Rule $rule, RuleVersion $old, RuleDraft $draft, CarbonImmutable $now): array
    {
        self::end($rule, $old, $now);

        return self::insert($context, $rule, $draft, $now, $old->id);
    }

    private static function end(Rule $rule, RuleVersion $old, CarbonImmutable $now): void
    {
        DB::update(
            "update rule_versions set valid_during = tstzrange(lower(valid_during), ?, '[)'), updated_at = now() where id = ?",
            [$now->toIso8601ZuluString('microsecond'), $old->id],
        );
        AggregateVersion::advance($rule, $rule->version);
    }

    /**
     * @return array{rule_id: string, rule_version_id: string, version: int}
     *
     * @throws Rejection `signature_required`
     */
    private static function insert(ActionContext $context, Rule $rule, RuleDraft $draft, CarbonImmutable $now, ?string $supersedes): array
    {
        $draft->requireSignature();
        $version = RuleVersion::query()->create([
            ...($draft->versionId === null ? [] : ['id' => $draft->versionId]),
            'rule_id' => $rule->id,
            'kind' => $draft->kind->name(),
            'params' => json_encode((object) $draft->params, JSON_THROW_ON_ERROR),
            'scope_type' => $draft->scopeType,
            'scope_id' => $draft->scopeId,
            'canonical_sentence' => $draft->sentence,
            'origin' => $draft->origin,
            'origin_ref' => $draft->originRef,
            'confirmed_by' => $context->actor->id,
            'confirmed_at' => $now,
            'valid_during' => '['.$now->toIso8601ZuluString('microsecond').',)',
            'supersedes_id' => $supersedes,
            'signed_key_fingerprint' => $draft->signedKeyFingerprint,
            'settles' => $draft->settles,
        ]);

        $context->record(RuleAgreed::class, $rule->id, [
            'rule_version_id' => $version->id,
            'kind' => $draft->kind->name(),
            'scope_type' => $draft->scopeType,
            'origin' => $draft->origin->value,
            'supersedes_id' => $supersedes,
        ]);
        self::changed($context, $draft->kind);

        return ['rule_id' => $rule->id, 'rule_version_id' => $version->id, 'version' => $rule->version];
    }

    private static function changed(ActionContext $context, RuleKind $kind): void
    {
        if ($kind instanceof FollowsAgreementChange) {
            $kind->agreementChanged($context);
        }
    }

    private static function open(string $versionId): bool
    {
        return DB::table('rule_versions')->where('id', $versionId)->whereRaw('upper_inf(valid_during)')->exists();
    }
}
