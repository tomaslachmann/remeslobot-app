<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Models;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Model a nastavení věty o změnách z konfigurace (`ai.change_sentence`), bez změny kódu; co v ní
 * chybí, je jako tah `tradesman`. Srovnání: `docs/research/07-model-vety-o-zmenach.md`.
 */
final readonly class ChangeSentenceModel
{
    public function __construct(private Models $models, private TurnModes $modes) {}

    public function port(): Model
    {
        $id = Config::get('ai.change_sentence.model');

        return $this->models->named(is_string($id) ? $id : null);
    }

    /** ID modelu, na kterém věta běží: co vrátí {@see self::port()}. */
    public function id(): string
    {
        $id = Config::get('ai.change_sentence.model');

        return is_string($id) ? $id : Config::string('ai.model');
    }

    public function thinking(): Thinking
    {
        return Thinking::fromConfig(Config::get('ai.change_sentence.thinking')) ?? $this->modes->of(AssistantMode::Tradesman)->thinking();
    }

    public function effort(): ?Effort
    {
        return Effort::fromConfig(Config::get('ai.change_sentence.effort'), 'AI_CHANGE_SENTENCE_EFFORT') ?? $this->modes->of(AssistantMode::Tradesman)->effort();
    }

    /**
     * Start aplikace odmítne nastavení věty, které model neumí, stejně jako u režimů (#345): jinak
     * by každá věta tiše skončila větou z kódu.
     *
     * @throws UnsupportedModeSettings
     */
    public function assertSupported(): void
    {
        try {
            $this->port()->assertSupports($this->thinking(), $this->effort());
        } catch (ModelFailed|InvalidArgumentException $e) {
            throw UnsupportedModeSettings::ofChangeSentence(ModelFailed::because($e->getMessage(), $e));
        }
    }
}
