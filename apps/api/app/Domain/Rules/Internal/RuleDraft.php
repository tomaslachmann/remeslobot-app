<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\ComposesSentence;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Ověřený vstup nové verze dohody: druh a rozsah z registrů, parametry podle druhu, rozsah, na
 * kterém druh smí platit, původ a kanonická věta. Druh, který větu skládá sám ({@see ComposesSentence}), ji
 * složí z ověřených parametrů a věta volajícího se nečte.
 */
final readonly class RuleDraft
{
    /**
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        public RuleKind $kind,
        public string $scopeType,
        public string $scopeId,
        public array $params,
        public string $sentence,
        public RuleOrigin $origin,
        public ?string $originRef,
    ) {}

    /**
     * @throws Rejection
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy (404)
     */
    public static function from(AgreeRule $command, string $companyId): self
    {
        $kind = app(RuleKinds::class)->get($command->kind);
        $scope = app(ScopeTypes::class)->get($command->scopeType);
        if (! in_array($scope->name(), $kind->scopeTypes(), true)) {
            throw new Rejection('scope_not_allowed', 'Tenhle druh dohody na takovém rozsahu platit nemůže.');
        }
        $origin = RuleOrigin::tryFrom($command->origin) ?? throw new Rejection('invalid_rule_origin', 'Neznámý původ dohody.');
        if ($origin === RuleOrigin::PersonMerge) {
            throw new Rejection('invalid_rule_origin', 'Tenhle původ vzniká jen sloučením lidí.');
        }
        if ($command->originRef !== null && ! Str::isUuid($command->originRef)) {
            throw new Rejection('invalid_rule_origin', 'Původ dohody musí odkazovat na záznam.');
        }
        $params = $kind->params($command->params);
        $sentence = $kind instanceof ComposesSentence ? $kind->sentence($params) : trim($command->canonicalSentence);
        if ($sentence === '') {
            throw new Rejection('canonical_sentence_required', 'Dohoda potřebuje větu, kterou potvrdíš.');
        }

        return new self(
            $kind,
            $scope->name(),
            $scope->scopeId($command->scopeId, $companyId),
            $params,
            $sentence,
            $origin,
            $command->originRef === null ? null : strtolower($command->originRef),
        );
    }

    /**
     * Táž dohoda na jiném rozsahu téhož typu (sloučení lidí, #1111): druh, parametry i kanonická věta
     * zůstanou, mění se jen ID rozsahu a původ.
     */
    public static function movedTo(RuleVersion $version, string $scopeId, RuleOrigin $origin, string $originRef): self
    {
        /** @var array<string, mixed> $params */
        $params = json_decode($version->params, true, flags: JSON_THROW_ON_ERROR);

        return new self(
            app(RuleKinds::class)->get($version->kind),
            $version->scope_type,
            $scopeId,
            $params,
            $version->canonical_sentence,
            $origin,
            $originRef,
        );
    }
}
