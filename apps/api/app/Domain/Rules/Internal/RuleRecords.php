<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Rules\Events\RuleAgreed;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\LocksBeforeAgreement;
use App\Domain\Rules\Rule;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Support\Database\TransactionLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Zápisy dohod: nová dohoda s první verzí a nahrazení verze. Pořadí zámků je u všech zápisů stejné: zámek druhu,
 * zámek rozsahu, teprve potom čas zápisu a zámky řádků (review #1431 kolo 3 L1); jinak by souběžný zápis mohl dostat
 * čas před verzí, kterou pak ukončuje, nebo by se dva zápisy zablokovaly navzájem. Zápisy na stejném druhu a rozsahu
 * jdou za sebou (zámek rozsahu), takže kontrola vynucené dohody na stejné úrovni vidí i souběžnou;
 * `EXCLUDE` v databázi je pojistka. Druh, jehož dohodu kód čte pod vlastním zámkem ({@see LocksBeforeAgreement}),
 * si ho vezme před řádkem a zámkem rozsahu té dohody. Každý zápis zaznamená `rule.agreed`.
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
        self::lockKind($context, $draft);
        self::lockScope($context, $draft);
        $now = CarbonImmutable::now();
        self::refuseConflict($draft, $now, null);
        self::endContradicted($draft, null, $now, $ends);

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
        self::lockKind($context, $draft);
        self::lockScope($context, $draft);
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
        self::refuseConflict($draft, $now, $old->id);
        self::endContradicted($draft, $old->id, $now, $ends);

        return self::replace($context, $rule, $old, $draft, $now);
    }

    /**
     * Přesune platnou verzi na jiný rozsah (sloučení lidí, #1111): ukončí ji a založí novou verzi téže
     * dohody s rozsahem z `$draft`. Verze zůstávají neměnné. Platí-li na cílovém rozsahu vynucená
     * dohoda stejného druhu se stejnými parametry, verze se jen ukončí a platí ta cílová. S jinými
     * parametry je to `merge_rule_conflict` a transakce akce se celá vrátí; `EXCLUDE` je pojistka.
     * TODO(#295): až půjde dohodu vypnout, má odmítnutí nabídnout i vypnutí jedné z dohod. Odporující dohody
     * ({@see AgreementRelation::Contradicts}) sloučení neukončí: platí obě a rozhoduje novější (review #1431 kolo 3 L2).
     *
     * @throws Rejection `rule_version_not_current`, `merge_rule_conflict`
     */
    public static function move(ActionContext $context, RuleVersion $old, RuleDraft $draft): void
    {
        self::lockScope($context, $draft);
        $now = CarbonImmutable::now();
        $rule = LockedAggregate::find(Rule::class, $old->rule_id);

        if ($rule->state !== RuleState::Active || ! self::open($old->id)) {
            throw new Rejection('rule_version_not_current', 'Dohoda jednoho z lidí se mezitím změnila. Zkus je sloučit znovu.');
        }
        $conflicting = self::conflicting($draft, $now, null)?->selectRaw('params = ?::jsonb as same', [$old->params])->first();
        if ($conflicting === null) {
            self::replace($context, $rule, $old, $draft, $now);

            return;
        }
        if ($conflicting->same !== true) {
            throw new Rejection('merge_rule_conflict', 'Oba mají vlastní dohodu stejného druhu s jiným nastavením. Uprav jednu tak, ať jsou stejné, a slouč znovu.', ['kind' => $old->kind]);
        }
        // TODO(#295): dohoda sloučeného tu zůstane `active` bez platné verze; stav nebo událost ukončení přijde s vypínačem.
        self::end($rule, $old, $now);
    }

    /**
     * Platné verze téhož druhu na rozsahu `$draft` kromě nahrazované `$superseded`, kterým nová odporuje
     * ({@see AgreementRelation::Contradicts}): karta je ukáže a zápis je ukončí (review #1431 kolo 2 S1). Ve firmě z kontextu.
     *
     * @return list<RuleVersion>
     */
    public static function contradicted(RuleDraft $draft, ?string $superseded): array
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
     * kolo 3 S1). Verze, která mezitím skončila sama, nevadí.
     *
     * @param  list<string>|null  $ends
     *
     * @throws Rejection `rule_contradicted_changed`
     */
    private static function endContradicted(RuleDraft $draft, ?string $superseded, CarbonImmutable $now, ?array $ends): void
    {
        $contradicted = self::contradicted($draft, $superseded);
        if ($ends !== null && array_diff(array_map(fn (RuleVersion $version) => $version->id, $contradicted), array_map(strtolower(...), $ends)) !== []) {
            throw new Rejection('rule_contradicted_changed', 'Mezitím se dohody změnily a tahle by ukončila i dohodu, kterou karta neříká. Navrhni ji znovu.');
        }
        foreach ($contradicted as $version) {
            self::end(LockedAggregate::find(Rule::class, $version->rule_id), $version, $now);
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
     */
    private static function insert(ActionContext $context, Rule $rule, RuleDraft $draft, CarbonImmutable $now, ?string $supersedes): array
    {
        $version = RuleVersion::query()->create([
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
        ]);

        $context->record(RuleAgreed::class, $rule->id, [
            'rule_version_id' => $version->id,
            'kind' => $draft->kind->name(),
            'scope_type' => $draft->scopeType,
            'origin' => $draft->origin->value,
            'supersedes_id' => $supersedes,
        ]);

        return ['rule_id' => $rule->id, 'rule_version_id' => $version->id, 'version' => $rule->version];
    }

    /**
     * Vynucená dohoda téhož druhu a tématu, která na stejné úrovni rozsahu platí od `$now` dál, je
     * nabídka nahrazení: odmítnutí s jejím ID. Volné druhy se můžou překrývat. Stav dohody se
     * tu (stejně jako v `EXCLUDE`) nečte, rozhoduje jen platnost verze.
     * TODO(#295): ukončení dohody (vypínač v Šuplíku) musí zavřít `valid_during` platné verze, jinak by tu
     * ukončená vynucená dohoda dál blokovala novou a nešla by ani nahradit. Ukončení bere zámek druhu
     * ({@see LocksBeforeAgreement}) stejně jako zápis, jinak by změnilo platné okno mimo zámek čtenářů.
     *
     * @throws Rejection
     */
    private static function refuseConflict(RuleDraft $draft, CarbonImmutable $now, ?string $superseded): void
    {
        $conflicting = self::conflicting($draft, $now, $superseded)?->value('id');

        if (is_string($conflicting)) {
            throw new Rejection(
                'rule_conflict',
                'Na stejné úrovni už platí dohoda stejného druhu. Chceš ji nahradit?',
                ['conflicting_rule_version_id' => $conflicting],
            );
        }
    }

    /**
     * Dotaz na vynucenou verzi téhož druhu a tématu, která na rozsahu návrhu platí od `$now` dál; u volného
     * druhu `null`, ty se můžou překrývat. Téma porovná stejná funkce jako `EXCLUDE` (`rule_version_topic()`, #260):
     * zákazy různých témat platí vedle sebe.
     */
    private static function conflicting(RuleDraft $draft, CarbonImmutable $now, ?string $superseded): ?Builder
    {
        if (! $draft->kind->enforced()) {
            return null;
        }

        return DB::table('rule_versions')
            ->where('kind', $draft->kind->name())
            ->where('scope_type', $draft->scopeType)
            ->where('scope_id', $draft->scopeId)
            ->whereRaw('rule_version_topic(params) = rule_version_topic(?::jsonb)', [json_encode((object) $draft->params, JSON_THROW_ON_ERROR)])
            ->whereRaw("valid_during && tstzrange(?, null, '[)')", [$now->toIso8601ZuluString('microsecond')])
            ->when($superseded !== null, fn ($query) => $query->where('id', '<>', $superseded));
    }

    private static function open(string $versionId): bool
    {
        return DB::table('rule_versions')->where('id', $versionId)->whereRaw('upper_inf(valid_during)')->exists();
    }

    private static function lockKind(ActionContext $context, RuleDraft $draft): void
    {
        if ($draft->kind instanceof LocksBeforeAgreement) {
            $draft->kind->lockBeforeAgreement($context);
        }
    }

    private static function lockScope(ActionContext $context, RuleDraft $draft): void
    {
        TransactionLock::acquire('rule_scope', implode(':', [$context->companyId(), $draft->kind->name(), $draft->scopeType, $draft->scopeId]));
    }
}
