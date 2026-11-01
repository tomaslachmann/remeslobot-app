<?php

namespace App\Support\Time;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Sloupec s názvem pásma jako `Timezone`. Zápis názvu ho ověří a uloží kanonický
 * (`Europe/Kiev` jako `Europe/Kyiv`). Čtení vezme uložený název beze změny, takže
 * nepadá na hodnotě, kterou dnešní pravidla zápisu odmítnou, a přečtená hodnota
 * se při uložení modelu zapíše stejně (model ji nepovažuje za změněnou).
 *
 * @implements CastsAttributes<Timezone, Timezone|string>
 */
final class TimezoneCast implements CastsAttributes, SerializesCastableAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Timezone
    {
        return is_string($value) ? Timezone::fromStored($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return ($value instanceof Timezone ? $value : Timezone::fromName((string) $value))->name;
    }

    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof Timezone ? $value->name : null;
    }
}
