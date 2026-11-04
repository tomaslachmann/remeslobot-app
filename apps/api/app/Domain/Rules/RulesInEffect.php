<?php

namespace App\Domain\Rules;

use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Scopes\ScopeTypes;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Která dohoda daného druhu pro cíl platí (ADR 0044, #259): ze všech platných verzí aktivních
 * dohod, jejichž rozsah cíl pokrývá, vyhraje ta nejkonkrétnější (zakázka > člověk > skupina >
 * role > firma). Na stejné úrovni rozsahu vyhraje novější verze (vynucené druhy tam mají nejvýš
 * jednu, `EXCLUDE`). Bez dohody platí výchozí věta druhu, má-li ji. Čte ve firmě z kontextu (RLS).
 */
final readonly class RulesInEffect
{
    public function __construct(
        private RuleKinds $kinds,
        private ScopeTypes $scopes,
    ) {}

    public function of(string $kind, RuleTarget $target, ?CarbonInterface $at = null): ?RuleInEffect
    {
        $module = $this->kinds->get($kind);
        $winner = null;
        $winnerRank = null;

        foreach ($this->candidates($module->name(), $at ?? CarbonImmutable::now()) as $row) {
            $scope = $this->scopes->get($row->scope_type);
            if (! $scope->covers($row->scope_id, $target)) {
                continue;
            }
            $rank = [$scope->specificity(), $row->valid_from, $row->id];
            if ($winnerRank === null || $rank > $winnerRank) {
                [$winner, $winnerRank] = [$row, $rank];
            }
        }

        if ($winner !== null) {
            /** @var array<string, mixed> $params */
            $params = json_decode($winner->params, true, flags: JSON_THROW_ON_ERROR);

            return RuleInEffect::agreement($module->name(), $winner->canonical_sentence, $params, $winner->id, $winner->scope_type, $winner->scope_id);
        }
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
