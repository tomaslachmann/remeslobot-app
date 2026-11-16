<?php

namespace App\Domain\Ai;

use InvalidArgumentException;

/**
 * Přemýšlení modelu před odpovědí. Co který model umí, ví překladač; kombinaci, kterou model
 * neumí, odmítne ještě před odesláním requestu.
 */
enum Thinking: string
{
    /** Bez přemýšlení. Jen modely, které ho umí vypnout. */
    case Off = 'off';

    /** Nejméně přemýšlení, které model dovolí (u modelu, který ho umí vypnout, žádné). */
    case Minimal = 'minimal';

    /**
     * Model sám rozhodne, kdy a jak dlouho přemýšlet. Umí ho každý model s jakýmkoli úsilím, i model,
     * který překladač nezná (invariant portu, drží ho kontraktní test překladačů): start aplikace
     * podle něj rozliší chybu konfigurace od režimu, který model neumí (review #373 L3).
     */
    case Adaptive = 'adaptive';

    /**
     * Přemýšlení z konfigurace; prázdné = žádné.
     *
     * @param  string|null  $setting  co hodnotu nastavuje (`--thinking`), aby chybová hláška radila správně
     *
     * @throws InvalidArgumentException když hodnotu doména nezná
     */
    public static function fromConfig(mixed $value, ?string $setting = null): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (is_string($value) ? self::tryFrom($value) : null)
            ?? throw new InvalidArgumentException(sprintf('Neznámé přemýšlení modelu `%s`%s.', is_scalar($value) ? $value : get_debug_type($value), $setting === null ? '' : " ({$setting})"));
    }
}
