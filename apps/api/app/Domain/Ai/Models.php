<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\Drivers;
use App\Domain\Ai\Internal\LazyModel;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Recording\RecordingModel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Port {@see Model} pro úkol s vlastním modelem v konfiguraci (zakladatel 5. 11. 2026: „můžeme
 * pouzivat ruzne modfely na ruzne veci“). Volající zná jen ID z konfigurace, tvar API poskytovatele
 * dál řeší ovladač z `ai.driver` (ADR 0041). Prompt model nenese: jedno volání, jeden port.
 *
 * Adaptér se sestaví až při volání, chybějící klíč se tak zaznamená jako selhání volání. Neznámý
 * ovladač a neplatné úsilí odmítne už start aplikace: kontrola režimů (#345) se ptá ovladače na
 * schopnosti modelu a dostane tutéž chybu. Úsilí z konfigurace jde do `Promptu` (ne do adaptéru),
 * aby bylo v záznamu volání.
 */
final readonly class Models
{
    public function __construct(private Application $app) {}

    /** @param  string|null  $id  ID modelu; `null` = model z konfigurace (`ai.model`) */
    public function named(?string $id): Model
    {
        $driver = Config::string('ai.driver');
        [$defaultEffort, $invalid] = self::configuredEffort();

        $inner = new LazyModel(fn (): Driver => $invalid !== null
            ? throw ModelFailed::because($invalid->getMessage(), $invalid)
            : $this->app->make(Drivers::class)->get($driver), $id);

        return new RecordingModel($inner, provider: $driver, model: $id ?? Config::string('ai.model'), pricing: $this->app->make(Pricing::class), defaultEffort: $defaultEffort, meters: $this->app->make(CallMeters::class));
    }

    /**
     * Model úlohy s vlastním blokem v konfiguraci ({@see ConfiguredModel}).
     *
     * @param  string  $key  klíč bloku (`ai.quarantine`)
     * @param  string  $env  předpona jeho proměnných prostředí (`AI_QUARANTINE`)
     */
    public function configured(string $key, string $env): ConfiguredModel
    {
        return new ConfiguredModel($this, $key, $env);
    }

    /** Je model `$id` v ceníku `ai.prices` (aplikace ho zná a umí spočítat jeho útratu)? */
    public function priced(string $id): bool
    {
        return $this->app->make(Pricing::class)->lists($id);
    }

    /**
     * Výchozí úsilí z `AI_EFFORT`, nebo chyba, když je neplatné.
     *
     * @return array{0: ?Effort, 1: ?InvalidArgumentException}
     */
    private static function configuredEffort(): array
    {
        try {
            return [Effort::fromConfig(Config::get('ai.effort'), 'AI_EFFORT'), null];
        } catch (InvalidArgumentException $e) {
            return [null, $e];
        }
    }
}
