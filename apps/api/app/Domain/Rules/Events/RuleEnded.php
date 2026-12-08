<?php

namespace App\Domain\Rules\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Dohoda skončila bez náhrady (#1616): řemeslník ji ukončil, nebo při sloučení lidí platí shodná dohoda výsledného.
 * `rule_version_id` je verze, která platila do okamžiku události. Věta ani rozsah (člověk) v payloadu nejsou (ADR 0040).
 */
final class RuleEnded implements EventType
{
    public function name(): string
    {
        return 'rule.ended';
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
        ];
    }
}
