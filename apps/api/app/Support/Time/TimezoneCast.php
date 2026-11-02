<?php

namespace App\Support\Time;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/**
 * Sloupec s názvem pásma jako `Timezone`. Čtení vezme uložený název beze změny
 * (`Timezone::fromStored`), zápis ho vždy ověří a uloží kanonický (`Europe/Kiev`
 * jako `Europe/Kyiv`). Hodnota se nekešuje, takže uložení modelu přečtené pásmo
 * nezapíše zpět.
 *
 * @implements CastsAttributes<Timezone, Timezone|string>
 */
final class TimezoneCast implements CastsAttributes, SerializesCastableAttributes
{
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): Timezone
    {
        if (! is_string($value)) {
            throw new LogicException(sprintf('Časové pásmo %s::$%s není načtené, chybí v select?', $model::class, $key));
        }

        return Timezone::fromStored($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if ($value === null) {
            throw new InvalidArgumentException('Časové pásmo chybí.');
        }

        return Timezone::fromName($value instanceof Timezone ? $value->name : $value)->name;
    }

    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof Timezone ? $value->name : null;
    }
}
