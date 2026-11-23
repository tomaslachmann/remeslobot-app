<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Ai\ConfiguredModel;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Models;
use App\Domain\Ai\StartupCheck;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use InvalidArgumentException;

/**
 * Model a nastavení věty o změnách z konfigurace (`ai.change_sentence`, {@see ConfiguredModel}), bez
 * změny kódu; co v ní chybí, je jako tah `tradesman`. Srovnání: `docs/research/07-model-vety-o-zmenach.md`.
 */
final readonly class ChangeSentenceModel implements StartupCheck
{
    private ConfiguredModel $configured;

    public function __construct(Models $models, private TurnModes $modes)
    {
        $this->configured = $models->configured('ai.change_sentence', 'AI_CHANGE_SENTENCE');
    }

    public function port(): Model
    {
        return $this->configured->port();
    }

    /** ID modelu, na kterém věta běží: co vrátí {@see self::port()}. */
    public function id(): string
    {
        return $this->configured->id();
    }

    public function thinking(): Thinking
    {
        return $this->configured->thinking() ?? $this->modes->of(AssistantMode::Tradesman)->thinking();
    }

    public function effort(): ?Effort
    {
        return $this->configured->effort() ?? $this->modes->of(AssistantMode::Tradesman)->effort();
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
            $this->configured->assertSupports($this->thinking(), $this->effort());
        } catch (ModelFailed|InvalidArgumentException $e) {
            throw UnsupportedModeSettings::ofChangeSentence(ModelFailed::because($e->getMessage(), $e));
        }
    }
}
