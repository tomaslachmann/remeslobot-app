<?php

namespace App\Domain\Ai\Internal\Transport\Anthropic;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Transport\Http\ProviderServices;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use Illuminate\Support\Facades\Config;

/**
 * Claude přes přímé Anthropic Messages API.
 */
final readonly class AnthropicDriver implements Driver
{
    public function name(): string
    {
        return 'anthropic';
    }

    public function model(?string $id = null): Model
    {
        $apiKey = Config::get('ai.anthropic.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw ModelFailed::because('Chybí Anthropic API klíč (ANTHROPIC_API_KEY).');
        }

        $baseUrl = Config::get('ai.anthropic.base_url');

        return new ProviderModel(
            'Anthropic',
            new AnthropicTranslator(
                model: $id ?? Config::string('ai.model'),
                maxTokens: Config::integer('ai.max_tokens'),
                images: Images::fromConfig(),
            ),
            ProviderServices::transport(
                'anthropic', is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : 'https://api.anthropic.com', new ApiKey($apiKey),
            ),
        );
    }

    /** Jen podle ID modelu: bez klíče, disku obrázků i limitu tokenů (review #373 S2). */
    public function assertSupports(Thinking $thinking, ?Effort $effort, ?string $id = null): void
    {
        AnthropicTranslator::assertModelSupports($id ?? Config::string('ai.model'), $thinking, $effort);
    }
}
