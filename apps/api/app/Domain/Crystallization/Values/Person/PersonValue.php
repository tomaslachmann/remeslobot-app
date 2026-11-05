<?php

namespace App\Domain\Crystallization\Values\Person;

use App\Domain\Crystallization\Values\StructuredValue;

/** Člověk z kontextu firmy (`who`): jeho `person_id` a jak ho řemeslník řekl. */
final readonly class PersonValue extends StructuredValue
{
    public const string NAME = 'person';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            'person_id' => ['type' => 'string', 'description' => 'id člověka z kontextu firmy; člověka, kterého kontext nemá, vrať jako new_person'],
            'said' => ['type' => 'string', 'description' => 'jak řemeslník člověka řekl'],
        ];
    }

    protected function nonEmpty(): array
    {
        return ['person_id'];
    }

    protected function referenceField(): string
    {
        return 'person_id';
    }
}
