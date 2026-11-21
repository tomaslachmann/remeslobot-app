<?php

namespace App\Domain\Rules;

use App\Domain\Rules\Scopes\ScopeTypes;
use Carbon\CarbonImmutable;

/**
 * Dohoda, která pro cíl platí ({@see RulesInEffect}): kanonická věta, parametry druhu, odkud je
 * (dohoda a verze, původ verze a odkaz na její zdroj, třeba šablonu oboru) a od kdy platí její verze.
 * U výchozí věty bez dohody ({@see RuleSource::Default}) dohoda, verze, rozsah, původ ani začátek
 * platnosti nejsou.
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
        public ?string $ruleId = null,
        public ?RuleOrigin $origin = null,
        public ?string $originRef = null,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public static function agreement(string $kind, string $sentence, array $params, string $versionId, string $scopeType, string $scopeId, CarbonImmutable $validFrom, string $ruleId, RuleOrigin $origin, ?string $originRef): self
    {
        return new self($kind, $sentence, RuleSource::Agreement, $params, $versionId, $scopeType, $scopeId, $validFrom, $ruleId, $origin, $originRef);
    }

    /** Popisek rozsahu dohody pro člověka (celá firma, jméno člověka…); výchozí věta bez dohody rozsah nemá. */
    public function scopeLabel(ScopeTypes $scopes): ?string
    {
        return $this->scopeType === null || $this->scopeId === null ? null : $scopes->get($this->scopeType)->label($this->scopeId);
    }

    public static function fallback(string $kind, string $sentence): self
    {
        return new self($kind, $sentence, RuleSource::Default);
    }
}
