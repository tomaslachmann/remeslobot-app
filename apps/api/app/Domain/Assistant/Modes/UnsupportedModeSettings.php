<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Ai\ConfiguredModel;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Model nepodporuje nastavení režimu (přemýšlení, úsilí). Aplikace s takovým nastavením
 * nenastartuje (#345, návrh §1.7) a eval odmítne nekompatibilní sadu před prvním voláním modelu.
 */
final class UnsupportedModeSettings extends LogicException
{
    /**
     * @param  string  $variables  proměnné, kterými jde model režimu změnit ({@see ConfiguredModel::modelVariables()})
     *
     * @throws self
     */
    public static function assertMode(Model $model, string $mode, Thinking $thinking, ?Effort $effort, string $variables): void
    {
        try {
            $model->assertSupports($thinking, $effort);
        } catch (ModelFailed $e) {
            throw self::ofMode($mode, $e, $variables);
        }
    }

    /** @param Closure(): void $check
     *
     * @throws self
     */
    public static function assertEval(string $label, Closure $check, ?string $fix = null): void
    {
        try {
            $check();
        } catch (UnsupportedModeSettings|ModelFailed|InvalidArgumentException $e) {
            // Ze startovní kontroly převezmi příčinu, ne návod pro nastavení aplikace.
            throw self::ofEval($label, $e instanceof self ? ($e->getPrevious() ?? $e) : $e, $fix);
        }
    }

    private static function ofEval(string $label, Throwable $reason, ?string $fix): self
    {
        $fix ??= 'Pro eval vyber kompatibilní model přes --model, uprav přemýšlení či úsilí tahu přes --thinking a --effort nebo uprav výběr případů (--case, v CI cases).';

        return new self("{$label}: {$reason->getMessage()} {$fix}", previous: $reason);
    }

    /** Model neumí nastavení jednoho režimu: opraví ho jiný model nebo výchozí úsilí. */
    public static function ofMode(string $mode, ModelFailed $reason, string $variables): self
    {
        return new self("Režim {$mode}: {$reason->getMessage()} Změňte {$variables} nebo AI_EFFORT, s tímhle modelem by každý tah selhal.", previous: $reason);
    }

    /** Model neumí nastavení věty o změnách: opraví ho její vlastní konfigurace, tah to neohrozí. */
    public static function ofChangeSentence(ModelFailed $reason): self
    {
        return new self("Věta o změnách: {$reason->getMessage()} Změňte AI_CHANGE_SENTENCE_MODEL, AI_CHANGE_SENTENCE_THINKING nebo AI_CHANGE_SENTENCE_EFFORT, s tímhle nastavením by každá věta skončila větou z kódu.", previous: $reason);
    }

    /**
     * Konfigurace modelu nejde použít pro žádný režim (neznámý ovladač, neplatné úsilí). Co opravit,
     * říká důvod; s režimem chyba nesouvisí (review #373 L1).
     */
    public static function ofConfiguration(ModelFailed $reason): self
    {
        return new self("Chybná konfigurace modelu: {$reason->getMessage()} S ní by selhal každý tah.", previous: $reason);
    }
}
