<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Scopes\ScopeType;

/**
 * Jedna dohoda, kterou Bára poslala v `propose_rule`: druh, rozsah a vstup příkazu {@see AgreeRuleCommand}. Stejně se
 * čte jediná dohoda volání i každá další z téže věty (`also`, #2538).
 */
final readonly class SentenceAgreement
{
    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    private function __construct(public RuleKind $kind, public ScopeType $scope, public string $scopeId, public array $params, public string $supersedes, public array $input) {}

    /**
     * Dohoda z polí `$given` (`sentence`, `scope`, `scope_id`, `params`, `supersedes`), nebo výsledek pro Báru, proč
     * navrhnout nejde.
     *
     * @param  array<mixed>  $given
     */
    public static function of(array $given, RuleKind $kind, RuleScopes $scopes): self|ToolOutcome
    {
        $text = fn (string $field): string => is_string($given[$field] ?? null) ? trim($given[$field]) : '';
        if ($text('scope') === '') {
            return new ToolOutcome(ProposeRuleTool::ASK_SCOPE);
        }
        $resolved = $scopes->resolve($text('scope'), $text('scope_id'));
        if ($resolved instanceof ToolOutcome) {
            return $resolved;
        }
        [$scope, $scopeId] = $resolved;
        $params = KindParams::of($given['params'] ?? null, $kind);
        $supersedes = $text('supersedes');

        return KindParams::refusal($kind, $params, $scope) ?? new self($kind, $scope, $scopeId, $params, $supersedes, [
            'kind' => $kind->name(), 'scope_type' => $scope->name(), 'sentence' => $text('sentence'),
            ...($scopeId === '' ? [] : ['scope_id' => $scopeId]),
            ...($params === [] ? [] : ['params' => $params]),
            ...(in_array($supersedes, ['', ProposeRuleTool::NO_REPLACEMENT], true) ? [] : ['supersedes' => $supersedes]),
        ]);
    }
}
