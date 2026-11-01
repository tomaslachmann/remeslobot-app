<?php

namespace App\Domain\Ai;

use Anthropic\Client;
use Anthropic\Messages\OutputConfig\Effort;
use App\Domain\Ai\Internal\BedrockModel;
use App\Domain\Ai\Internal\Evals\RunEvalsCommand;
use App\Domain\Ai\Internal\ModelCall;
use App\Domain\Ai\Internal\Pricing;
use App\Domain\Ai\Internal\RecordingModel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

/**
 * Modul AI: zapojí port {@see Model} podle `config/ai.php`, záznam volání, jeho mazání a eval sadu.
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FakeModel::class, fn () => new FakeModel);

        // Ne singleton: konfigurace (a s ní model) se čte při každém získání portu.
        $this->app->bind(Model::class, function (Application $app): Model {
            $driver = Config::string('ai.driver');

            $inner = match ($driver) {
                'bedrock' => $this->bedrock(),
                'fake' => $app->make(FakeModel::class),
                default => throw ModelFailed::because("Neznámý ovladač modelu `{$driver}` v config/ai.php."),
            };

            /** @var array<string, array{input: float|int, output: float|int, cache_read: float|int, cache_write: float|int}> $prices */
            $prices = Config::array('ai.prices');

            return new RecordingModel(
                $inner,
                provider: $driver,
                model: Config::string('ai.model'),
                pricing: new Pricing($prices),
                retentionDays: Config::integer('ai.calls.retention_days'),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RunEvalsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('model:prune', ['--model' => [ModelCall::class]])->dailyAt('03:10');
        });
    }

    private function bedrock(): BedrockModel
    {
        $apiKey = Config::get('ai.bedrock.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw ModelFailed::because('Chybí Bedrock API klíč (AWS_BEARER_TOKEN_BEDROCK).');
        }

        $region = Config::string('ai.bedrock.region');
        $baseUrl = Config::get('ai.bedrock.base_url');
        $timeout = Config::integer('ai.bedrock.timeout');
        $connectTimeout = Config::integer('ai.bedrock.connect_timeout');

        // HTTP jde přes Laravel klienta (Guzzle), takže na něj platí Http::fake a preventStrayRequests.
        $transporter = Http::withMiddleware(
            fn (callable $handler) => fn ($request, array $options) => $handler($request, $options + [
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
            ]),
        )->buildClient();

        $client = new Client(
            apiKey: $apiKey,
            baseUrl: is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : "https://bedrock-runtime.{$region}.amazonaws.com/anthropic",
            requestOptions: [
                'transporter' => $transporter,
                'maxRetries' => Config::integer('ai.bedrock.max_retries'),
            ],
            openTelemetry: false,
        );

        $effort = Config::get('ai.effort');

        return new BedrockModel(
            $client,
            model: Config::string('ai.model'),
            maxTokens: Config::integer('ai.max_tokens'),
            effort: is_string($effort) && $effort !== ''
                ? Effort::tryFrom($effort) ?? throw ModelFailed::because("Neznámé úsilí modelu `{$effort}` (AI_EFFORT).")
                : null,
        );
    }
}
