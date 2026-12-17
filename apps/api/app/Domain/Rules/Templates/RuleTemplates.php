<?php

namespace App\Domain\Rules\Templates;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\RuleOrigin;
use Illuminate\Support\Facades\DB;

/**
 * Šablony dohod oborů (#262): sdílená data bez RLS, stejná pro všechny firmy. Seznámení z nich ukáže výchozí dohody
 * oboru a jedním „ano“ je potvrdí celé (`AdoptRuleTemplates`, karta `adopt_rule_templates`, #305).
 */
final readonly class RuleTemplates
{
    /**
     * Obory, pro které nějaká šablona je (klíče `trade`), abecedně. Který z nich patří firmě, určí Bára z oboru firmy
     * (volný text); kód obor firmy nečte (ADR 0041).
     *
     * @return list<string>
     */
    public function trades(): array
    {
        /** @var list<string> $trades */
        $trades = DB::table('rule_templates')->distinct()->orderBy('trade')->pluck('trade')->all();

        return $trades;
    }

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

    /**
     * Šablony oboru, ze kterých firma z kontextu ještě nikdy dohodu nepotvrdila, v pořadí oboru. Šablona, ze které
     * dohodu firma má, ať dnes platí, nebo ji ukončila či nahradila, mezi nimi není: potvrzení ji nezdvojí ani neobnoví
     * (#1616 „šablonu po ukončení znovu nenabízet“). Stejný výběr ukáže karta i zapíše potvrzení. Šablony čte dřív
     * než dohody firmy, ať pořadí čtení sedí se zámkem potvrzení.
     *
     * @return list<RuleTemplate>
     *
     * @throws Rejection `rule_template_not_found`, když obor žádnou šablonu nemá
     */
    public function notAdopted(string $trade): array
    {
        $templates = $this->ofTrade($trade);
        if ($templates === []) {
            throw new Rejection('rule_template_not_found', 'Pro tenhle obor výchozí dohody nemám.');
        }

        return $this->withoutAdopted($templates, $this->adopted());
    }

    /**
     * Obory, ze kterých firma z kontextu ještě něco nepotvrdila ({@see notAdopted()}), abecedně: z nich se dá výchozí
     * dohody nabídnout. Prázdný seznam, když firma má všechno. Který z oborů je její, neví kód, ale model (ADR 0041).
     *
     * @return list<string>
     */
    public function tradesToOffer(): array
    {
        $adopted = $this->adopted();

        return array_values(array_filter($this->trades(), fn (string $trade) => $this->withoutAdopted($this->ofTrade($trade), $adopted) !== []));
    }

    /** @return list<string> šablony (id), ze kterých firma z kontextu dohodu má, ať dnes platí, nebo ne */
    private function adopted(): array
    {
        /** @var list<object{origin_ref: string}> $rows */
        $rows = DB::select('select distinct origin_ref from rule_versions where origin = ? and origin_ref is not null', [RuleOrigin::Template->value]);

        return array_column($rows, 'origin_ref');
    }

    /**
     * @param  list<RuleTemplate>  $templates
     * @param  list<string>  $adopted
     * @return list<RuleTemplate>
     */
    private function withoutAdopted(array $templates, array $adopted): array
    {
        return array_values(array_filter($templates, fn (RuleTemplate $template) => ! in_array($template->id, $adopted, true)));
    }
}
