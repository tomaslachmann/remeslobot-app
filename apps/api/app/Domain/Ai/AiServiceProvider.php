<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\Drivers;
use App\Domain\Ai\Internal\Evals\RunEvalsCommand;
use App\Domain\Ai\Internal\Fake\FakeDriver;
use App\Domain\Ai\Internal\LazyModel;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Recording\RecordingModel;
use App\Domain\Ai\Internal\Transport\Anthropic\AnthropicDriver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Modul AI: zapojí port {@see Model} podle `config/ai.php`, záznam volání, jeho mazání a eval sadu.
 *
 * @phpstan-import-type PriceList from Pricing
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FakeModel::class, fn () => new FakeModel);

        // Nový poskytovatel = nový ovladač u svého transportu a řádek tady.
        $this->app->tag([AnthropicDriver::class, FakeDriver::class], Drivers::TAG);
        $this->app->bind(Drivers::class, fn (Application $app) => new Drivers($app->tagged(Drivers::TAG)));

        $this->app->bind(Pricing::class, function (): Pricing {
            /** @var PriceList $prices */
            $prices = Config::array('ai.prices');

            return new Pricing($prices);
        });

        // Ne singleton: konfigurace (a s ní model) se čte při každém získání portu. Adaptér
        // se sestaví až při volání, chyba konfigurace se tak zaznamená jako selhání volání.
        // Úsilí z konfigurace jde do `Promptu` (ne do adaptéru), aby bylo v záznamu volání.
        $this->app->bind(RecordingModel::class, function (Application $app): RecordingModel {
            $driver = Config::string('ai.driver');
            [$defaultEffort, $invalid] = self::configuredEffort();

            // Neplatné úsilí rozbije každé volání (a zaznamená se), ne sestavení tříd s portem.
            // Schopnosti modelu ověří ovladač bez klíče (kontrola režimů při startu, #345).
            $inner = new LazyModel(
                fn (): Model => $invalid !== null
                    ? throw ModelFailed::because($invalid->getMessage(), $invalid)
                    : $app->make(Drivers::class)->get($driver)->model(),
                fn (Thinking $thinking, ?Effort $effort) => $invalid !== null
                    ? throw ModelFailed::because($invalid->getMessage(), $invalid)
                    : $app->make(Drivers::class)->get($driver)->assertSupports($thinking, $effort),
            );

            return new RecordingModel($inner, provider: $driver, model: Config::string('ai.model'), pricing: $app->make(Pricing::class), defaultEffort: $defaultEffort);
        });
        $this->app->alias(RecordingModel::class, Model::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            // Chybné `AI_EFFORT` nahlásí jednou při startu procesu (worker, příkaz, deploy), ne při
            // každém HTTP requestu; volání pak selhávají a zaznamenají se (viz `register`).
            $invalid = self::configuredEffort()[1];
            if ($invalid !== null) {
                report($invalid);
            }

            $this->commands([RunEvalsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Každou hodinu: záznam zmizí nejvýš hodinu po konci retence (ADR 0040).
            $schedule->command('model:prune', ['--model' => [ModelCall::class]])->hourlyAt(10);
        });
    }

    /**
     * Výchozí úsilí z `AI_EFFORT`, nebo chyba, když je neplatné.
     *
     * @return array{0: ?Effort, 1: ?InvalidArgumentException}
     */
    private static function configuredEffort(): array
    {
        try {
            return [Effort::fromConfig(Config::get('ai.effort')), null];
        } catch (InvalidArgumentException $e) {
            return [null, $e];
        }
    }
}
