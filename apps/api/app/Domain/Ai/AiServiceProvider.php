<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\Drivers;
use App\Domain\Ai\Internal\Evals\RunEvalsCommand;
use App\Domain\Ai\Internal\Fake\FakeDriver;
use App\Domain\Ai\Internal\LazyModel;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Recording\RecordingModel;
use App\Domain\Ai\Internal\Transport\Bedrock\BedrockDriver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Modul AI: zapojí port {@see Model} podle `config/ai.php`, záznam volání, jeho mazání a eval sadu.
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FakeModel::class, fn () => new FakeModel);

        // Nový poskytovatel = nový ovladač u svého transportu a řádek tady.
        $this->app->tag([BedrockDriver::class, FakeDriver::class], Drivers::TAG);
        $this->app->bind(Drivers::class, function (Application $app): Drivers {
            /** @var iterable<Driver> $drivers */
            $drivers = $app->tagged(Drivers::TAG);

            return new Drivers($drivers);
        });

        $this->app->bind(Pricing::class, function (): Pricing {
            /** @var array<string, array{input: float|int, output: float|int, cache_read: float|int, cache_write: float|int}> $prices */
            $prices = Config::array('ai.prices');

            return new Pricing($prices);
        });

        // Ne singleton: konfigurace (a s ní model) se čte při každém získání portu. Adaptér
        // se sestaví až při volání, chyba konfigurace se tak zaznamená jako selhání volání.
        // Úsilí z konfigurace jde do `Promptu` (ne do adaptéru), aby bylo v záznamu volání.
        $this->app->bind(RecordingModel::class, function (Application $app): RecordingModel {
            $driver = Config::string('ai.driver');
            try {
                [$defaultEffort, $invalid] = [Effort::fromConfig(Config::get('ai.effort')), null];
            } catch (InvalidArgumentException $e) {
                [$defaultEffort, $invalid] = [null, $e];
            }

            // Neplatné úsilí rozbije každé volání (a zaznamená se), ne sestavení tříd s portem.
            $inner = new LazyModel(fn (): Model => $invalid !== null
                ? throw ModelFailed::because($invalid->getMessage(), $invalid)
                : $app->make(Drivers::class)->get($driver)->model());

            return new RecordingModel($inner, provider: $driver, model: Config::string('ai.model'), pricing: $app->make(Pricing::class), defaultEffort: $defaultEffort);
        });
        $this->app->alias(RecordingModel::class, Model::class);
    }

    public function boot(): void
    {
        // Chybné `AI_EFFORT` nahlásí hned při startu; volání pak selhávají (viz `register`).
        try {
            Effort::fromConfig(Config::get('ai.effort'));
        } catch (InvalidArgumentException $e) {
            report($e);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([RunEvalsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Každou hodinu: záznam zmizí nejvýš hodinu po konci retence (ADR 0040).
            $schedule->command('model:prune', ['--model' => [ModelCall::class]])->hourlyAt(10);
        });
    }
}
