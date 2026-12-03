<?php

namespace App\Domain\Ai;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Model úlohy s vlastním blokem v konfiguraci (`ai.<úloha>`: `model`, `thinking`, `effort`), třeba
 * věta o změnách nebo karanténa. Mění se bez změny kódu; co v bloku chybí (`null`), je výchozí
 * hodnota portu (`ai.model`, `AI_EFFORT`), o přemýšlení rozhodne volající. Jedno místo pro čtení
 * nastavení i pro kontrolu při startu, ať ji každá úloha nepíše znovu.
 */
final readonly class ConfiguredModel
{
    /**
     * @param  string  $key  klíč bloku v konfiguraci (`ai.quarantine`)
     * @param  string  $env  předpona proměnných prostředí bloku pro chybové hlášení (`AI_QUARANTINE`)
     */
    public function __construct(private Models $models, private string $key, private string $env) {}

    public function port(): Model
    {
        return $this->models->named($this->ownId());
    }

    /** ID modelu, na kterém úloha běží: co vrátí {@see self::port()}. */
    public function id(): string
    {
        return $this->ownId() ?? Config::string('ai.model');
    }

    /**
     * Čím jde model úlohy změnit, pro chybové hlášení: vlastní proměnná (`AI_CUSTOMER_MODEL`), nebo
     * bez ní `AI_MODEL` a vlastní proměnná jako druhá možnost.
     */
    public function modelVariables(): string
    {
        return $this->ownId() !== null ? "{$this->env}_MODEL" : "AI_MODEL nebo {$this->env}_MODEL";
    }

    /**
     * Je vlastní model úlohy v ceníku `ai.prices`? Překlep nebo model, který aplikace nezná, by jinak
     * prošel startem (kontrola přemýšlení `adaptive` model nezná) a selhalo by až každé volání u
     * poskytovatele. Výchozí model se tady neověřuje: mimo ceník běží s odhadem útraty a alarmem.
     *
     * @throws ModelFailed vlastní model mimo ceník
     */
    public function assertOwnModelPriced(): void
    {
        $id = $this->ownId();
        if ($id !== null && ! $this->models->priced($id)) {
            throw ModelFailed::because("Model `{$id}` z {$this->env}_MODEL aplikace nezná (není v ceníku `ai.prices`).");
        }
    }

    /** Vlastní model úlohy z jejího bloku v konfiguraci; `null` = výchozí `ai.model`. */
    public function ownId(): ?string
    {
        $id = Config::get("{$this->key}.model");

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @throws InvalidArgumentException neznámé přemýšlení v konfiguraci */
    public function thinking(): ?Thinking
    {
        return Thinking::fromConfig(Config::get("{$this->key}.thinking"));
    }

    /** @throws InvalidArgumentException neznámé úsilí v konfiguraci */
    public function effort(): ?Effort
    {
        return Effort::fromConfig(Config::get("{$this->key}.effort"), "{$this->env}_EFFORT");
    }

    /**
     * Umí model úlohy přemýšlení `$thinking` s úsilím `$effort`? Pro kontrolu při startu aplikace:
     * s nastavením, které model neumí, by každé volání úlohy selhalo.
     *
     * @throws ModelFailed model kombinaci neumí, nebo je konfigurace neplatná (s důvodem)
     */
    public function assertSupports(Thinking $thinking, ?Effort $effort): void
    {
        $this->port()->assertSupports($thinking, $effort);
    }
}
