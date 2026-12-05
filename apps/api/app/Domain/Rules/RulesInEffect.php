<?php

namespace App\Domain\Rules;

use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Scopes\ScopeTypes;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Která dohoda daného druhu pro cíl platí (ADR 0044, #259): ze všech platných verzí aktivních
 * dohod, jejichž rozsah cíl pokrývá, vyhraje ta nejkonkrétnější (zakázka > člověk > skupina >
 * role > firma). Na stejné úrovni rozsahu vyhraje novější verze (vynucené druhy tam mají nejvýš
 * jednu, `EXCLUDE`). Volné věty platí všechny najednou ({@see all()}, #261). Bez dohody platí
 * výchozí věta druhu, má-li ji. Čte ve firmě z kontextu (RLS).
 *
 * @phpstan-type VersionRow object{id: string, rule_id: string, kind: string, params: string, scope_type: string, scope_id: string, canonical_sentence: string, origin: string, origin_ref: ?string, valid_from: string}
 */
final readonly class RulesInEffect
{
    public function __construct(
        private RuleKinds $kinds,
        private ScopeTypes $scopes,
    ) {}

    /**
     * Jedna dohoda druhu pro cíl: nejkonkrétnější, na stejné úrovni novější; bez dohody výchozí
     * věta druhu, nebo `null`. U druhu, jehož dohody platí najednou, je to jen ta první z {@see all()}.
     */
    public function of(string $kind, RuleTarget $target, ?CarbonInterface $at = null): ?RuleInEffect
    {
        $module = $this->kinds->get($kind);

        return $this->covering($module, $target, $at)[0] ?? $this->fallback($module);
    }

    /**
     * Všechny dohody druhu, které pro cíl platí: u druhu, jehož dohody platí najednou (volné věty,
     * {@see RuleKind::stacks()}), každá, která cíl pokrývá, od nejkonkrétnější a na stejné úrovni od
     * novější; u ostatních jen ta z {@see of()}. Bez dohody výchozí věta druhu, má-li ji.
     *
     * @return list<RuleInEffect>
     */
    public function all(string $kind, RuleTarget $target, ?CarbonInterface $at = null): array
    {
        $module = $this->kinds->get($kind);
        $covering = $this->covering($module, $target, $at);
        if (! $module->stacks()) {
            $covering = array_slice($covering, 0, 1);
        }
        $fallback = $this->fallback($module);

        return $covering !== [] || $fallback === null ? $covering : [$fallback];
    }

    /**
     * Každá platná dohoda druhu, jejíž rozsah cíl pokrývá, od nejkonkrétnější a na stejné úrovni od novější, i u druhu,
     * kde jinak platí jen jedna ({@see of()}); bez výchozí věty. Pro druh, jehož dohoda mluví jen o části věci (oblast
     * „nikdy nezahajuj“, #260): ten si z vrstev sám vybere první, která se na věc vztahuje.
     *
     * @return list<RuleInEffect>
     */
    public function layered(string $kind, RuleTarget $target, ?CarbonInterface $at = null): array
    {
        return $this->covering($this->kinds->get($kind), $target, $at);
    }

    /**
     * Z vrstev {@see layered()} první dohoda, která se vztahuje na téma `$topic`: bez tématu, nebo s tímto tématem
     * (`params.topic`, stejně jako `rule_version_topic()` v databázi). Konkrétnější dohoda jiného tématu obecnější
     * dohodu nezruší. Sdílí ho druhy, jejichž dohoda mluví jen o jedné oblasti („nikdy nezahajuj“, samostatnost).
     *
     * @param  list<RuleInEffect>  $layers
     */
    public static function onTopic(array $layers, string $topic): ?RuleInEffect
    {
        return array_find($layers, function (RuleInEffect $rule) use ($topic): bool {
            $ruleTopic = $rule->params['topic'] ?? null;

            return ! is_string($ruleTopic) || $ruleTopic === $topic;
        });
    }

    /**
     * Platné dohody druhu přesně na rozsahu (typ a uložené `scope_id`), od novější: co nová dohoda
     * na stejné úrovni může nahradit (`supersedes`, `propose_rule`, #261).
     *
     * @return list<RuleInEffect>
     */
    public function onScope(string $kind, string $scopeType, string $scopeId, ?CarbonInterface $at = null): array
    {
        $rows = array_filter(
            $this->candidates($this->kinds->get($kind)->name(), $at),
            fn (object $row) => $row->scope_type === $scopeType && $row->scope_id === $scopeId,
        );

        return $this->newestFirst($rows);
    }

    /**
     * Všechny platné dohody firmy, každého druhu a rozsahu, od novější: co firma s Bárou teď má dohodnuté
     * (oddíl Dohody v Šuplíku, `RuleBook`) a které šablony oboru už platí (`AdoptRuleTemplates`, #262).
     *
     * @return list<RuleInEffect>
     */
    public function everything(?CarbonInterface $at = null): array
    {
        return $this->newestFirst($this->candidates(null, $at));
    }

    /**
     * @param  array<array-key, VersionRow>  $rows
     * @return list<RuleInEffect>
     */
    private function newestFirst(array $rows): array
    {
        usort($rows, fn (object $a, object $b): int => [$b->valid_from, $b->id] <=> [$a->valid_from, $a->id]);

        return array_map($this->agreement(...), $rows);
    }

    /**
     * Platné dohody druhu, jejichž rozsah cíl pokrývá, od nejkonkrétnější; na stejné úrovni od novější.
     *
     * @return list<RuleInEffect>
     */
    private function covering(RuleKind $module, RuleTarget $target, ?CarbonInterface $at): array
    {
        $covering = [];

        foreach ($this->candidates($module->name(), $at) as $row) {
            $scope = $this->scopes->get($row->scope_type);
            if (! $scope->covers($row->scope_id, $target)) {
                continue;
            }
            $covering[] = ['rank' => [$scope->specificity(), $row->valid_from, $row->id], 'rule' => $this->agreement($row)];
        }
        usort($covering, fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        return array_column($covering, 'rule');
    }

    /** @param  VersionRow  $row */
    private function agreement(object $row): RuleInEffect
    {
        /** @var array<string, mixed> $params */
        $params = json_decode($row->params, true, flags: JSON_THROW_ON_ERROR);
        $validFrom = CarbonImmutable::createFromFormat('Y-m-d\\TH:i:s.u', $row->valid_from, 'UTC')
            ?? throw new UnexpectedValueException("Začátek platnosti {$row->valid_from} nemá tvar.");

        return RuleInEffect::agreement($row->kind, $row->canonical_sentence, $params, $row->id, $row->scope_type, $row->scope_id, $validFrom, $row->rule_id, RuleOrigin::from($row->origin), $row->origin_ref);
    }

    private function fallback(RuleKind $module): ?RuleInEffect
    {
        $fallback = $module->fallback();

        return $fallback === null ? null : RuleInEffect::fallback($module->name(), $fallback);
    }

    /**
     * Jediné místo, které říká, co „platí“: verze platné v okamžiku `$at` (bez něj teď) u aktivních dohod,
     * jen druhu `$kind`, nebo všech druhů; `valid_from` v UTC s mikrosekundami, takže se dá porovnat jako text.
     *
     * @return list<VersionRow>
     */
    private function candidates(?string $kind, ?CarbonInterface $at): array
    {
        $bindings = [RuleState::Active->value, ($at ?? CarbonImmutable::now())->toIso8601ZuluString('microsecond')];
        $kindFilter = $kind === null ? '' : 'and v.kind = ?';
        if ($kind !== null) {
            $bindings[] = $kind;
        }

        /** @var list<VersionRow> */
        return DB::select(<<<SQL
            select v.id, v.rule_id, v.kind, v.params, v.scope_type, v.scope_id, v.canonical_sentence, v.origin, v.origin_ref,
                   to_char(lower(v.valid_during) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US') as valid_from
            from rule_versions v
            join rules r on r.company_id = v.company_id and r.id = v.rule_id
            where r.state = ? and v.valid_during @> ?::timestamptz {$kindFilter}
            SQL, $bindings);
    }
}
