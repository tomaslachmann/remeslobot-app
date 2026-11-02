<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use LogicException;

/**
 * Hledání rodiny modelu podle ID u poskytovatele: rodina je podřetězec ID, takže sedí i geo
 * profily a prefixy platformy (`eu.anthropic.claude-haiku-5-5`, `anthropic.claude-haiku-5-5`).
 */
final class ModelFamily
{
    /**
     * Hodnota první rodiny, kterou ID modelu obsahuje; `null`, když žádnou.
     *
     * @template T
     *
     * @param  array<string, T>  $families  rodina => hodnota
     * @return T|null
     */
    public static function find(string $model, array $families): mixed
    {
        foreach ($families as $family => $value) {
            if (str_contains($model, $family)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Hodnota parametru poskytovatele pro omezené přemýšlení (`off`, `minimal`) podle tabulky
     * rodin. Model, který tabulka nezná, omezené přemýšlení nedostane (umí jen `adaptive`).
     *
     * @param  array<string, array{off: string|null, minimal: string}>  $families  rodina => hodnota; `null` = neumí
     *
     * @throws ModelFailed když model přemýšlení neumí
     * @throws LogicException když volající pošle `adaptive`: to omezené není a tabulka ho nemá
     */
    public static function limitedThinking(string $model, Thinking $thinking, array $families): string
    {
        if ($thinking === Thinking::Adaptive) {
            throw new LogicException('Přemýšlení `adaptive` není omezené, tabulka rodin ho neurčuje.');
        }

        $value = self::find($model, $families)[$thinking->value] ?? null;

        return $value ?? throw ModelFailed::because("Model `{$model}` neumí přemýšlení `{$thinking->value}`.");
    }
}
