<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\Internal\Drivers;
use App\Domain\Ai\Internal\Fake\FakeDriver;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Recording\RecordingModel;
use App\Domain\Ai\Internal\Spending\Rates\FetchUsdRateCommand;
use App\Domain\Ai\Internal\Spending\Rates\Sources\Cnb\CnbUsdRateSource;
use App\Domain\Ai\Internal\Spending\Rates\Sources\UsdRateSource;
use App\Domain\Ai\Internal\Spending\Rates\StoredSpendConversion;
use App\Domain\Ai\Internal\Transport\Anthropic\AnthropicDriver;
use App\Domain\Ai\Internal\Transport\Azure\AzureDriver;
use App\Domain\Ai\Internal\Transport\Mistral\MistralDriver;
use App\Domain\Ai\Internal\Viewing\ModelCallsCommand;
use App\Domain\Ai\Spending\SpeechSpend;
use App\Domain\Ai\Spending\SpendConversion;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

/**
 * Modul AI: zapojí port {@see Model} podle `config/ai.php`, záznam volání, jeho mazání, prohlížení
 * (`model:calls`), měření útraty ({@see CallMeters}, eval sada) a převod útraty na koruny
 * denním kurzem ČNB ({@see SpendConversion}).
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

        // Řeč má vlastní ceník i model pro odhad (#2446); počítá ji týž Pricing.
        $this->app->when(SpeechSpend::class)->needs(Pricing::class)->give(function (): Pricing {
            /** @var PriceList $prices */
            $prices = Config::array('ai.speech.prices');

            return new Pricing($prices, Config::string('ai.speech.unpriced_estimate_model'));
        });

        // Ne singleton: konfigurace (a s ní model) se čte při každém získání portu ({@see Models}).
        $this->app->bind(RecordingModel::class, fn (Application $app): Model => $app->make(Models::class)->named(null));
        $this->app->alias(RecordingModel::class, Model::class);

        $this->app->bind(SpendConversion::class, StoredSpendConversion::class);
        $this->app->bind(UsdRateSource::class, CnbUsdRateSource::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Každou hodinu: záznam zmizí nejvýš hodinu po konci retence (ADR 0040).
            $schedule->command('model:prune', ['--model' => [ModelCall::class]])->hourlyAt(10);
            // Po vyhlášení lístku ČNB (pracovní dny po 14:30 pražského času, #1117) a ještě jednou
            // později pro zpožděný lístek; druhé stažení téhož lístku nic nezdvojí.
            foreach (['14:45', '16:30'] as $time) {
                $schedule->command(FetchUsdRateCommand::class)->dailyAt($time)->timezone(FetchUsdRateCommand::TIMEZONE)->onOneServer()->withoutOverlapping(10);
            }
        });

        // `artisan serve` pouští do požadavků jen vyjmenované proměnné; bez tajemství by výkaz řeči (#2446) i telefon (#255) dostaly 401.
        ServeCommand::$passthroughVariables = array_values(array_unique([...ServeCommand::$passthroughVariables, 'VOICE_SPEND_SECRET', 'VOICE_REQUEST_SECRET']));

        if ($this->app->runningInConsole()) {
            $this->commands([ModelCallsCommand::class, FetchUsdRateCommand::class]);
        }
    }
}
