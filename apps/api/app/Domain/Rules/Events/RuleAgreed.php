<?php

namespace App\Domain\Rules\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Rules\RuleOrigin;

/**
 * Řemeslník potvrdil novou verzi dohody; `supersedes_id` je verze, kterou nahradila. Věta ani
 * rozsah (člověk) v payloadu nejsou (ADR 0040), jen ID verze a fakta.
 */
final class RuleAgreed implements EventType
{
    public function name(): string
    {
        return 'rule.agreed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'rule';
    }

    public function payload(): array
    {
        return [
            'rule_version_id' => Field::id(),
            'kind' => Field::code(),
            'scope_type' => Field::code(),
            'origin' => Field::oneOf(...RuleOrigin::cases()),
            'supersedes_id' => Field::id()->nullable(),
        ];
    }
}
