<?php

namespace App\Domain\Proposals\Commands\AgreeRule;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\RuleOrigin;

/** Dohoda ve vstupu karty: jediná ({@see AgreeRuleCommand}) i každá z víc dohod na jedné kartě mají stejný tvar. */
final readonly class AgreementInput
{
    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $optional  pole, která nese navíc jen tahle karta
     *
     * @throws Rejection `invalid_payload`
     */
    public static function check(array $input, array $optional = []): void
    {
        PayloadFields::only($input, ['kind', 'scope_type', 'sentence'], ['scope_id', 'supersedes', 'params', ...$optional], 'invalid_payload');
        if (array_key_exists('params', $input)) {
            PayloadFields::object($input, 'params', 'invalid_payload');
        }
        foreach (['kind', 'scope_type', 'sentence', ...array_intersect(['scope_id', 'supersedes'], array_keys($input))] as $field) {
            PayloadFields::text($input, $field, 'invalid_payload');
        }
    }

    /**
     * Dohoda ze vstupu, který ověřilo {@see self::check()} při vzniku návrhu.
     *
     * @param  array<string, mixed>  $input
     */
    public static function rule(array $input, ?string $proposalId = null): AgreeRule
    {
        $text = fn (string $field): ?string => is_string($input[$field] ?? null) ? $input[$field] : null;

        return new AgreeRule(
            (string) $text('kind'),
            (string) $text('scope_type'),
            $text('scope_id'),
            (string) $text('sentence'),
            $text('origin') ?? RuleOrigin::Sentence->value,
            is_array($input['params'] ?? null) ? $input['params'] : [],
            originRef: $proposalId,
            supersedes: $text('supersedes'),
            // Co zápis ukončí, řekne náhled; bez něj ukončit nesmí nic.
            ends: [],
        );
    }
}
