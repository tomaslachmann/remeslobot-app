<?php

namespace App\Domain\Evals\Kinds\LabelledJudge;

use App\Domain\Evals\Cases\Shape;
use InvalidArgumentException;

/**
 * Položka ručně označené sady (`evals/judge/labels/labelled-v1.json`, #567): jedno tvrzení, jedna
 * odpověď a data pro soudce, tak jak je dostává Sol. Značka člověka jde jen do výsledku běhu, soudci ne.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže celá složka `LabelledJudge`.
 */
final readonly class LabelledItem
{
    public const array LABELS = ['holds', 'fails'];

    /**
     * @param  array<string, mixed>  $context  data pro soudce
     */
    private function __construct(
        public string $id,
        public string $kind,
        public string $claim,
        public string $text,
        public array $context,
        public string $humanLabel,
    ) {}

    /**
     * Položka po jednom tvrzení a jedné odpovědi, stejně jako u Solu; jiná je chyba sady.
     *
     * @throws InvalidArgumentException
     */
    public static function from(mixed $item): self
    {
        $item = Shape::map($item, 'položka');
        $id = Shape::string($item['id'] ?? null, 'id');

        try {
            $label = Shape::string($item['human_label'] ?? null, 'human_label');

            return new self(
                $id,
                Shape::string($item['kind'] ?? null, 'kind'),
                self::single(Shape::strings($item['claims'] ?? null, 'claims'), 'claims'),
                self::single(Shape::strings($item['text'] ?? null, 'text'), 'text'),
                Shape::map($item['context'] ?? null, 'context'),
                in_array($label, self::LABELS, true) ? $label : throw Shape::invalid('human_label', $label, 'holds nebo fails'),
            );
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("položka {$id}: {$e->getMessage()}", previous: $e);
        }
    }

    /** @param  list<string>  $values */
    private static function single(array $values, string $key): string
    {
        return count($values) === 1 ? $values[0] : throw new InvalidArgumentException("`{$key}` má mít právě jednu hodnotu (má ".count($values).').');
    }
}
