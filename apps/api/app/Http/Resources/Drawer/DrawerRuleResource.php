<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Rules\Book\RuleBookEntry;
use App\Domain\Rules\RuleOrigin;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * Jedna platná dohoda v oddílu Pravidla (#295). `sentence` je kanonická věta dohody. `origin` říká, odkud je:
 * věta řemeslníka (`sentence`), seznámení (`onboarding`), šablona oboru (`template`), návrh parťáka (`proposal`) a
 * sloučení lidí (`person_merge`), to vše potvrdil řemeslník, nebo výchozí dohoda od produktu (`default`), kterou nová
 * firma dostala při registraci a kterou jde změnit jako každou jinou. `scope` je, pro koho platí: typ rozsahu, jeho ID a popisek pro člověka
 * (celá firma, jméno člověka). `enforced` je dohoda, kterou drží kód; ostatní jsou věty, kterými se Bára řídí.
 * `valid_from` je okamžik, od kdy platí tahle verze. `rule_version_id` je verze, kterou ukončí vypínač.
 *
 * @property RuleBookEntry $resource
 */
final class DrawerRuleResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{rule_id: string, rule_version_id: string, kind: string, sentence: string, origin: RuleOrigin, scope: array{type: string, id: string, label: string}, enforced: bool, valid_from: string} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $rule = $entry->rule;

        return [
            'rule_id' => self::agreed($rule->ruleId),
            'rule_version_id' => self::agreed($rule->versionId),
            'kind' => $rule->kind,
            'sentence' => $rule->sentence,
            /** @var RuleOrigin */
            'origin' => self::agreed($rule->origin),
            'scope' => ['type' => self::agreed($rule->scopeType), 'id' => self::agreed($rule->scopeId), 'label' => $entry->scopeLabel],
            'enforced' => $entry->enforced,
            'valid_from' => self::agreed($rule->validFrom)->toIso8601ZuluString('microsecond'),
        ];
    }

    /**
     * Hodnota, kterou má každá dohoda; chybí jen výchozí větě bez dohody a tu kniha dohod nepouští.
     *
     * @template T
     *
     * @param  T|null  $value
     * @return T
     */
    private static function agreed(mixed $value): mixed
    {
        return $value ?? throw new LogicException('Oddíl Pravidla dostal větu bez dohody: chybí jí verze, rozsah nebo původ.');
    }
}
