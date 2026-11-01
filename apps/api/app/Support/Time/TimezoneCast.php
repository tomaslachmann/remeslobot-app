<?php

namespace App\Support\Time;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Sloupec s názvem pásma jako `Timezone`. Zápis název ověří a uloží kanonický
 * (`Europe/Kiev` jako `Europe/Kyiv`).
 *
 * @implements CastsAttributes<Timezone, Timezone|string>
 */
final class TimezoneCast implements CastsAttributes, SerializesCastableAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Timezone
    {
        return is_string($value) ? Timezone::fromName($value) : null;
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
