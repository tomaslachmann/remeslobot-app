<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\Internal\Drivers;
use App\Domain\Ai\Internal\Fake\FakeDriver;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Recording\RecordingModel;
use App\Domain\Ai\Internal\Transport\Anthropic\AnthropicDriver;
use App\Domain\Ai\Internal\Transport\Azure\AzureDriver;
use App\Domain\Ai\Internal\Transport\Mistral\MistralDriver;
use App\Domain\Ai\Internal\Viewing\ModelCallsCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

/**
 * Modul AI: zapojí port {@see Model} podle `config/ai.php`, záznam volání, jeho mazání, prohlížení
 * (`model:calls`) a měření útraty ({@see CallMeters}, eval sada).
 *
 * @phpstan-import-type PriceList from Pricing
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FakeModel::class, fn () => new FakeModel);
        $this->app->singleton(CallMeters::class);

        // Nový poskytovatel = nový ovladač u svého transportu a řádek tady.
        $this->app->tag([AnthropicDriver::class, AzureDriver::class, MistralDriver::class, FakeDriver::class], Drivers::TAG);
        $this->app->bind(Drivers::class, fn (Application $app) => new Drivers($app->tagged(Drivers::TAG)));

        $this->app->bind(Pricing::class, function (): Pricing {
            /** @var PriceList $prices */
            $prices = Config::array('ai.prices');

            return new Pricing($prices, Config::string('ai.unpriced_estimate_model'));
        });

        // Ne singleton: konfigurace (a s ní model) se čte při každém získání portu ({@see Models}).
        $this->app->bind(RecordingModel::class, fn (Application $app): Model => $app->make(Models::class)->named(null));
        $this->app->alias(RecordingModel::class, Model::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Každou hodinu: záznam zmizí nejvýš hodinu po konci retence (ADR 0040).
            $schedule->command('model:prune', ['--model' => [ModelCall::class]])->hourlyAt(10);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ModelCallsCommand::class]);
        }
    }
}
