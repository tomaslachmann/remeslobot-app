<?php

namespace App\Support\Validation;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Validator, který u porovnání s jiným polem vezme text z `validation.compared_to_field` (#378).
 *
 * Laravel do `:date` (after, after_or_equal, before, before_or_equal, date_equals) a do `:value`
 * (gt, gte, lt, lte) dosadí buď hodnotu, nebo jméno jiného pole. Česky jeden text obojí neunese:
 * jméno pole potřebuje slovo „pole“ ve správném pádě (#359), hodnota ho mít nesmí („větší než
 * pole 0“). Každý takový text má proto v `lang/cs/validation.php` dvojče pro jiné pole a tady se
 * vybere podle toho, co framework dosadí. Vlastní text (inline nebo `custom`) zůstane, jak je.
 */
final class FieldComparisonValidator extends Validator
{
    /**
     * @param  string  $message
     * @param  string  $attribute
     * @param  string  $rule
     * @param  array<int, mixed>  $parameters
     * @return string
     */
    public function makeReplacements($message, $attribute, $rule, $parameters)
    {
        $variant = $this->fieldVariant($message, $rule);
        $parameter = $parameters[0] ?? '';
        $namesField = $variant !== null && is_string($parameter) && $this->namesField($rule, $parameter);

        return parent::makeReplacements($namesField ? $variant : $message, $attribute, $rule, $parameters);
    }

    /** Stejné rozhodnutí jako `replaceGt` a `replaceBefore` ve frameworku. */
    private function namesField(string $rule, string $parameter): bool
    {
        if (in_array($rule, $this->sizeRules, true)) {
            // gt/gte/lt/lte: jméno, když druhé pole nemá hodnotu (jinak dosadí jeho velikost).
            // Číslo v pravidle (`gt:0`) jde ve frameworku stejnou větví, ale je to hodnota.
            return is_null($this->getValue($parameter)) && ! is_numeric($parameter);
        }

        // after/before/date_equals…: co se nedá přečíst jako datum, je jméno pole.
        return strtotime($parameter) === false;
    }

    /** Dvojče standardního textu pravidla (u velikosti podle typu); vlastní text dvojče nemá. */
    private function fieldVariant(string $message, string $rule): ?string
    {
        $rule = Str::snake($rule);
        $key = array_search($message, Arr::dot([$rule => $this->translator->get("validation.{$rule}")]), true);
        if (! is_string($key)) {
            return null;
        }

        $variant = $this->translator->get($variantKey = "validation.compared_to_field.{$key}");

        return is_string($variant) && $variant !== $variantKey ? $variant : null;
    }
}
