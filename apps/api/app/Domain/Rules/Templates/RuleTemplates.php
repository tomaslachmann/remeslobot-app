<?php

namespace App\Domain\Rules\Templates;

use Illuminate\Support\Facades\DB;

/**
 * Šablony dohod oborů (#262): sdílená data bez RLS, stejná pro všechny firmy. Seznámení z nich ukáže výchozí dohody
 * oboru a jedním „ano“ je potvrdí celé (`AdoptRuleTemplates`).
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
        $templates = [];
        /** @var object{id: string, trade: string, kind: string, scope_type: string, params: string, canonical_sentence: string} $row */
        foreach (DB::table('rule_templates')->where('trade', $trade)->orderBy('position')->get(['id', 'trade', 'kind', 'scope_type', 'params', 'canonical_sentence']) as $row) {
            /** @var array<string, mixed> $params */
            $params = json_decode($row->params, true, flags: JSON_THROW_ON_ERROR);
            $templates[] = new RuleTemplate($row->id, $row->trade, $row->kind, $row->scope_type, $params, $row->canonical_sentence);
        }

        return $templates;
    }
}
