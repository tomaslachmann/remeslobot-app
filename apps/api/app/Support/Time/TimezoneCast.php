<?php

namespace App\Support\Time;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Sloupec s názvem pásma jako `Timezone`. Čtení vezme uložený název beze změny
 * (`Timezone::fromStored`). Zápis název vždy ověří a uloží kanonický (`Europe/Kiev`
 * jako `Europe/Kyiv`), ať přijde jako text, nebo jako `Timezone`.
 *
 * Jediná výjimka je přečtená hodnota zapsaná zpět do téhož modelu: Eloquent ji při
 * uložení předá sem, a kdyby se kanonizovala, samotné čtení by model změnilo.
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
        if ($value instanceof Timezone && $value->name === $model->getRawOriginal($key)) {
            return $value->name;
        }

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
