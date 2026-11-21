<?php

namespace App\Domain\Rules;

use Carbon\CarbonImmutable;

/**
 * Dohoda, která pro cíl platí ({@see RulesInEffect}): kanonická věta, parametry druhu, odkud je
 * a od kdy platí její verze. U výchozí věty bez dohody ({@see RuleSource::Default}) verze, rozsah
 * ani začátek platnosti nejsou.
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
        public ?CarbonImmutable $validFrom = null,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public static function agreement(string $kind, string $sentence, array $params, string $versionId, string $scopeType, string $scopeId, CarbonImmutable $validFrom): self
    {
        return new self($kind, $sentence, RuleSource::Agreement, $params, $versionId, $scopeType, $scopeId, $validFrom);
    }

    public static function fallback(string $kind, string $sentence): self
    {
        return new self($kind, $sentence, RuleSource::Default);
    }
}
