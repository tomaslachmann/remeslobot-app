<?php

namespace App\Domain\Events;

use App\Domain\Events\Schema\ForbiddenFields;
use InvalidArgumentException;
use LogicException;

/**
 * Registr typů událostí (ADR 0040). Typ se zaregistruje pod {@see EventsServiceProvider::TYPES};
 * registr odmítne dvě stejná jména i schéma se zakázaným polem a payload pustí do logu,
 * jen když přesně odpovídá schématu.
 */
final class EventTypes
{
    /** @var array<class-string<EventType>, EventType> */
    private array $types = [];

    /**
     * @param  iterable<EventType>  $types
     */
    public function __construct(iterable $types)
    {
        $names = [];

        foreach ($types as $type) {
            if (isset($names[$type->name()])) {
                throw new LogicException(sprintf('Typ události %s je registrovaný dvakrát (%s, %s).', $type->name(), $names[$type->name()], $type::class));
            }
            if (($forbidden = ForbiddenFields::in($type)) !== []) {
                throw new LogicException(sprintf('Payload události %s nesmí obsahovat osobní údaje (ADR 0040): %s.', $type->name(), implode(', ', $forbidden)));
            }

            $names[$type->name()] = $type::class;
            $this->types[$type::class] = $type;
        }
    }

    /**
     * @param  class-string<EventType>  $class
     */
    public function get(string $class): EventType
    {
        return $this->types[$class] ?? throw new LogicException("Typ události {$class} není registrovaný (EventsServiceProvider::TYPES).");
    }

    /**
     * @return list<EventType>
     */
    public function all(): array
    {
        return array_values($this->types);
    }

    /**
     * Payload musí mít přesně pole ze schématu a každé s hodnotou, kterou pole přijme.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertPayload(EventType $type, array $payload): void
    {
        $schema = $type->payload();
        $unknown = array_diff_key($payload, $schema);
        $missing = array_diff_key($schema, $payload);
        $invalid = array_keys(array_filter(
            array_intersect_key($payload, $schema),
            fn (mixed $value, string $field) => ! $schema[$field]->accepts($value),
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($unknown !== [] || $missing !== [] || $invalid !== []) {
            throw new InvalidArgumentException(sprintf(
                'Payload události %s neodpovídá schématu: navíc [%s], chybí [%s], neplatné [%s].',
                $type->name(),
                implode(', ', array_keys($unknown)),
                implode(', ', array_keys($missing)),
                implode(', ', $invalid),
            ));
        }
    }
}
