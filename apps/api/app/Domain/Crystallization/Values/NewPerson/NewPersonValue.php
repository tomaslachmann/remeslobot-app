<?php

namespace App\Domain\Crystallization\Values\NewPerson;

use App\Domain\Crystallization\Values\StructuredValue;

/**
 * Člověk, kterého kontext firmy nemá: jen jak ho řemeslník řekl. Není to nejasnost (ta je
 * otázka), ale fakt; nového zákazníka Bára sama nezakládá.
 */
final readonly class NewPersonValue extends StructuredValue
{
    public const string NAME = 'new_person';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['said' => ['type' => 'string', 'description' => 'jak řemeslník nového člověka řekl']];
    }

    protected function nonEmpty(): array
    {
        return ['said'];
    }
}
