<?php

namespace App\Domain\Drawer\Records;

use Closure;

/**
 * Hodnota v řádku nebo záznamu šuplíku, kterou druh dává jen aplikaci ke kreslení, ne Báře
 * (#949): třeba tvary jména zákazníka pro avatar a větu, nebo průběh zakázky ze všech návštěv
 * firmy, který by Bára přisoudila řemeslníkovi. Které hodnoty to jsou, určuje druh; obecné čtení
 * je jen rozbalí pro aplikaci ({@see unwrap()}), nebo vynechá pro model ({@see strip()}), podle
 * druhu se nevětví. Drahou hodnotu dá druh jako {@see later()}: spočítá se, až když si ji aplikace rozbalí, pohled
 * pro model ji zahodí a nic se nečte.
 */
final readonly class AppOnly
{
    /** @param  Closure(): mixed|null  $compute */
    public function __construct(public mixed $value, private ?Closure $compute = null) {}

    /**
     * Hodnota jen pro aplikaci, která se spočítá až při rozbalení, v kontextu firmy, ve kterém vznikla.
     *
     * @param  Closure(): mixed  $compute
     */
    public static function later(Closure $compute): self
    {
        return new self(null, $compute);
    }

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
        return array_map(self::open(...), $data);
    }

    private static function open(mixed $value): mixed
    {
        return match (true) {
            $value instanceof self => self::open($value->compute === null ? $value->value : ($value->compute)()),
            is_array($value) => self::unwrap($value),
            default => $value,
        };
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
