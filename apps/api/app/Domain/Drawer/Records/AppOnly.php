<?php

namespace App\Domain\Drawer\Records;

/**
 * Hodnota v řádku nebo záznamu šuplíku, kterou druh dává jen aplikaci ke kreslení, ne Báře
 * (#949): třeba tvary jména zákazníka pro avatar a větu, nebo průběh zakázky ze všech návštěv
 * firmy, který by Bára přisoudila řemeslníkovi. Které hodnoty to jsou, určuje druh; obecné čtení
 * je jen rozbalí pro aplikaci ({@see unwrap()}), nebo vynechá pro model ({@see strip()}), podle
 * druhu se nevětví.
 */
final readonly class AppOnly
{
    public function __construct(public mixed $value) {}

    /**
     * Každá hodnota pole jen pro aplikaci, klíče a pořadí zůstanou.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, self>
     */
    public static function each(array $values): array
    {
        return array_map(fn (mixed $value) => new self($value), $values);
    }

    /**
     * Pole pro aplikaci: hodnoty jen pro ni rozbalené, i ve vnořených polích.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @return array<TKey, mixed>
     */
    public static function unwrap(array $data): array
    {
        return array_map(fn (mixed $value) => match (true) {
            $value instanceof self => is_array($value->value) ? self::unwrap($value->value) : $value->value,
            is_array($value) => self::unwrap($value),
            default => $value,
        }, $data);
    }

    /**
     * Pole pro model: bez hodnot jen pro aplikaci, i ve vnořených polích.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @return array<TKey, mixed>
     */
    public static function strip(array $data): array
    {
        $stripped = [];

        foreach ($data as $key => $value) {
            if (! $value instanceof self) {
                $stripped[$key] = is_array($value) ? self::strip($value) : $value;
            }
        }

        // Seznam zůstane seznamem, ne objektem s mezerami v klíčích.
        return array_is_list($data) ? array_values($stripped) : $stripped;
    }
}
