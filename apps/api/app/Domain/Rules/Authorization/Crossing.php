<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RuleInEffect;

/** Střet dvou dohod, o kterém rozhodne řemeslník ({@see Crossings}): jedna úkon pouští, druhá ho drží. */
final readonly class Crossing
{
    public function __construct(public RuleInEffect $allows, public RuleInEffect $holds) {}

    /** Táž dvojice verzí je týž střet. */
    public function key(): string
    {
        return self::keyOf([(string) $this->allows->versionId, (string) $this->holds->versionId]);
    }

    /** @param  array{string, string}  $versions */
    public static function keyOf(array $versions): string
    {
        sort($versions);

        return implode(':', $versions);
    }

    public function involves(RuleInEffect $rule): bool
    {
        return in_array($rule->versionId, [$this->allows->versionId, $this->holds->versionId], true);
    }
}
