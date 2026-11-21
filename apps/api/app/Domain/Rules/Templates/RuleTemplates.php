<?php

namespace App\Domain\Rules\Templates;

use App\Domain\Actions\Rejection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Šablony dohod oborů (#262): sdílená data bez RLS, stejná pro všechny firmy. Seznámení z nich ukáže výchozí dohody
 * oboru ({@see self::ofTrade()}) a potvrzené řádky předá akci `AdoptRuleTemplates` ({@see self::find()}).
 */
final readonly class RuleTemplates
{
    /**
     * Šablony oboru `$trade` v pořadí, v jakém je seznámení ukáže; neznámý obor nemá žádnou.
     *
     * @return list<RuleTemplate>
     */
    public function ofTrade(string $trade): array
    {
        return $this->rows(DB::table('rule_templates')->where('trade', $trade));
    }

    /**
     * Šablony s ID `$ids` (každá jednou, v pořadí oboru).
     *
     * @param  list<string>  $ids
     * @return list<RuleTemplate>
     *
     * @throws Rejection `rule_template_not_found`, když některé ID šablona není
     */
    public function find(array $ids): array
    {
        $wanted = array_values(array_unique(array_map(strtolower(...), $ids)));
        $valid = array_values(array_filter($wanted, fn (string $id) => Str::isUuid($id)));
        $found = $valid === [] ? [] : $this->rows(DB::table('rule_templates')->whereIn('id', $valid));
        if ($wanted === [] || count($found) !== count($wanted)) {
            throw new Rejection('rule_template_not_found', 'Takovou výchozí dohodu oboru neznám.');
        }

        return $found;
    }

    /** @return list<RuleTemplate> */
    private function rows(Builder $query): array
    {
        $templates = [];
        /** @var object{id: string, trade: string, kind: string, scope_type: string, params: string, canonical_sentence: string} $row */
        foreach ($query->orderBy('trade')->orderBy('position')->get(['id', 'trade', 'kind', 'scope_type', 'params', 'canonical_sentence']) as $row) {
            /** @var array<string, mixed> $params */
            $params = json_decode($row->params, true, flags: JSON_THROW_ON_ERROR);
            $templates[] = new RuleTemplate($row->id, $row->trade, $row->kind, $row->scope_type, $params, $row->canonical_sentence);
        }

        return $templates;
    }
}
