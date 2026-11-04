<?php

namespace App\Domain\Ai\Internal\Transport\Anthropic;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Transport\Http\StreamingHttpTransport;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

/**
 * Claude přes přímé Anthropic Messages API.
 */
final readonly class AnthropicDriver implements Driver
{
    public function name(): string
    {
        return 'anthropic';
    }

    public function model(): Model
    {
        $apiKey = Config::get('ai.anthropic.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw ModelFailed::because('Chybí Anthropic API klíč (ANTHROPIC_API_KEY).');
        }

        $baseUrl = Config::get('ai.anthropic.base_url');

        return new ProviderModel(
            'Anthropic',
            new AnthropicTranslator(
                model: Config::string('ai.model'),
                maxTokens: Config::integer('ai.max_tokens'),
                images: new Images(Storage::disk(Config::string('ai.images.disk'))),
            ),
            new StreamingHttpTransport(
                baseUrl: is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : 'https://api.anthropic.com',
                authentication: new ApiKey($apiKey),
                timeout: Config::integer('ai.anthropic.timeout'),
                connectTimeout: Config::integer('ai.anthropic.connect_timeout'),
                // Odpověď se streamuje: nejdelší ticho mezi dvěma kusy streamu.
                readTimeout: Config::integer('ai.anthropic.read_timeout'),
                maxRetries: Config::integer('ai.anthropic.max_retries'),
            ),
        );
    }

    /** Jen podle ID modelu: bez klíče, disku obrázků i limitu tokenů (review #373 S2). */
    public function assertSupports(Thinking $thinking, ?Effort $effort): void
    {
        AnthropicTranslator::assertModelSupports(Config::string('ai.model'), $thinking, $effort);
    }
}
