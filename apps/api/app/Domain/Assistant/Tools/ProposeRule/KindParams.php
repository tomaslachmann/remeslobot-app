<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Ai\ToolCall;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\Kinds\RuleKind;

/**
 * Parametry dohody, které Bára u `propose_rule` posílá k vynuceným druhům z věty ({@see ParamsFromSentence}, #260 b3):
 * schéma pole `params` z vlastností všech nabízených druhů a parametry jednoho volání pro jeho druh. Druh parametry
 * ověří sám při zápisu; tady se jen vybere, co k druhu patří, ať vlastnost jiného druhu návrh neshodí.
 */
final readonly class KindParams
{
    /** Nejasnou větu Bára nenavrhne (#260 b3). TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Jen u druhů %s: parametry dohody z řemeslníkovy věty, kartu s větou z nich složím sama. '
        .'Když z věty není jasné, co přesně chce (zakazuje, nebo povoluje, jakou oblast zpráv, v kolik), nic nenavrhuj a zeptej se ho.';

    /**
     * Schéma pole `params` pro druhy `$kinds`, nebo `null`, když žádný parametry z věty nebere.
     *
     * @param  list<RuleKind>  $kinds
     * @return array<string, mixed>|null
     */
    public static function schema(array $kinds): ?array
    {
        $withParams = array_values(array_filter($kinds, fn (RuleKind $kind) => $kind instanceof ParamsFromSentence));
        if ($withParams === []) {
            return null;
        }

        return [
            'type' => 'object',
            'properties' => array_merge(...array_map(fn (ParamsFromSentence $kind) => $kind->paramsSchema(), $withParams)),
            'additionalProperties' => false,
            'description' => sprintf(self::DESCRIPTION, implode(', ', array_map(fn (RuleKind $kind) => $kind->name(), $withParams))),
        ];
    }

    /**
     * Parametry volání `$call` pro druh `$kind`: jen jeho vlastnosti a bez prázdných; druh bez parametrů z věty žádné.
     *
     * @return array<string, mixed>
     */
    public static function of(ToolCall $call, RuleKind $kind): array
    {
        $given = $call->input['params'] ?? null;
        if (! $kind instanceof ParamsFromSentence || ! is_array($given)) {
            return [];
        }

        return array_filter(array_intersect_key($given, $kind->paramsSchema()), fn (mixed $value) => $value !== null);
    }
}
