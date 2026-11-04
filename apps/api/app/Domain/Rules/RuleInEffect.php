<?php

namespace App\Domain\Rules;

/**
 * Dohoda, která pro cíl platí ({@see RulesInEffect}): kanonická věta, parametry druhu a odkud je.
 * U výchozí věty bez dohody ({@see RuleSource::Default}) verze ani rozsah nejsou.
 */
final readonly class RuleInEffect
{
    /**
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        public string $kind,
        public string $sentence,
        public RuleSource $source,
        public array $params = [],
        public ?string $versionId = null,
        public ?string $scopeType = null,
        public ?string $scopeId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public static function agreement(string $kind, string $sentence, array $params, string $versionId, string $scopeType, string $scopeId): self
    {
        return new self($kind, $sentence, RuleSource::Agreement, $params, $versionId, $scopeType, $scopeId);
    }

    public static function fallback(string $kind, string $sentence): self
    {
        return new self($kind, $sentence, RuleSource::Default);
    }
}
