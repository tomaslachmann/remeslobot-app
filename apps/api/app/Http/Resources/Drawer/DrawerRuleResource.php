<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Rules\Book\RuleBookEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jedna platná dohoda v oddílu Pravidla (#295). `sentence` je kanonická věta dohody. `origin` říká, odkud je:
 * věta řemeslníka (`sentence`), seznámení (`onboarding`), šablona oboru (`template`), nebo návrh parťáka
 * (`proposal`); vždy ji potvrdil řemeslník. `scope` je, pro koho platí: typ rozsahu, jeho ID a popisek pro člověka
 * (celá firma, jméno člověka). `enforced` je dohoda, kterou drží kód; ostatní jsou věty, kterými se Bára řídí.
 * `valid_from` je okamžik, od kdy platí tahle verze. `rule_version_id` je verze, kterou ukončí vypínač.
 *
 * @property RuleBookEntry $resource
 */
final class DrawerRuleResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{rule_id: string, rule_version_id: string, kind: string, sentence: string, origin: string, scope: array{type: string, id: string, label: string}, enforced: bool, valid_from: string} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $rule = $entry->rule;

        return [
            'rule_id' => (string) $rule->ruleId,
            'rule_version_id' => (string) $rule->versionId,
            'kind' => $rule->kind,
            'sentence' => $rule->sentence,
            'origin' => (string) $rule->origin?->value,
            'scope' => ['type' => (string) $rule->scopeType, 'id' => (string) $rule->scopeId, 'label' => $entry->scopeLabel],
            'enforced' => $entry->enforced,
            'valid_from' => (string) $rule->validFrom?->toIso8601ZuluString('microsecond'),
        ];
    }
}
