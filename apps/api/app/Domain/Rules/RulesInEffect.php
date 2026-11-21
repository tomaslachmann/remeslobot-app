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
     * Platné dohody druhu přesně na rozsahu (typ a uložené `scope_id`), od novější: co nová dohoda
     * na stejné úrovni může nahradit (`supersedes`, `propose_rule`, #261).
     *
     * @return list<RuleInEffect>
     */
    public function onScope(string $kind, string $scopeType, string $scopeId, ?CarbonInterface $at = null): array
    {
        $module = $this->kinds->get($kind);
        $rules = [];
        foreach ($this->candidates($module->name(), $at ?? CarbonImmutable::now()) as $row) {
            if ($row->scope_type === $scopeType && $row->scope_id === $scopeId) {
                $rules[] = ['rank' => [$row->valid_from, $row->id], 'rule' => $this->agreement($module, $row)];
            }
        }
        usort($rules, fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        return array_column($rules, 'rule');
    }

    /**
     * Platné dohody druhu, jejichž rozsah cíl pokrývá, od nejkonkrétnější; na stejné úrovni od novější.
     *
     * @return list<RuleInEffect>
     */
    private function covering(RuleKind $module, RuleTarget $target, ?CarbonInterface $at): array
    {
        $covering = [];

        foreach ($this->candidates($module->name(), $at ?? CarbonImmutable::now()) as $row) {
            $scope = $this->scopes->get($row->scope_type);
            if (! $scope->covers($row->scope_id, $target)) {
                continue;
            }
            $covering[] = ['rank' => [$scope->specificity(), $row->valid_from, $row->id], 'rule' => $this->agreement($module, $row)];
        }
        usort($covering, fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        return array_column($covering, 'rule');
    }

    /** @param  object{id: string, params: string, scope_type: string, scope_id: string, canonical_sentence: string, valid_from: string}  $row */
    private function agreement(RuleKind $module, object $row): RuleInEffect
    {
        /** @var array<string, mixed> $params */
        $params = json_decode($row->params, true, flags: JSON_THROW_ON_ERROR);
        $validFrom = CarbonImmutable::createFromFormat('Y-m-d\\TH:i:s.u', $row->valid_from, 'UTC')
            ?? throw new UnexpectedValueException("Začátek platnosti {$row->valid_from} nemá tvar.");

        return RuleInEffect::agreement($module->name(), $row->canonical_sentence, $params, $row->id, $row->scope_type, $row->scope_id, $validFrom);
    }

    private function fallback(RuleKind $module): ?RuleInEffect
    {
        $fallback = $module->fallback();

        return $fallback === null ? null : RuleInEffect::fallback($module->name(), $fallback);
    }

    /**
     * Verze druhu platné v okamžiku `$at` u aktivních dohod; `valid_from` v UTC s mikrosekundami,
     * takže se dá porovnat jako text.
     *
     * @return list<object{id: string, params: string, scope_type: string, scope_id: string, canonical_sentence: string, valid_from: string}>
     */
    private function candidates(string $kind, CarbonInterface $at): array
    {
        /** @var list<object{id: string, params: string, scope_type: string, scope_id: string, canonical_sentence: string, valid_from: string}> */
        return DB::select(<<<'SQL'
            select v.id, v.params, v.scope_type, v.scope_id, v.canonical_sentence,
                   to_char(lower(v.valid_during) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US') as valid_from
            from rule_versions v
            join rules r on r.company_id = v.company_id and r.id = v.rule_id
            where v.kind = ? and r.state = ? and v.valid_during @> ?::timestamptz
            SQL, [$kind, RuleState::Active->value, $at->toIso8601ZuluString('microsecond')]);
    }
}
