<?php

namespace App\Domain\Ai\Internal\Transport\Bedrock;

use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

/**
 * Claude přes Amazon Bedrock: Messages API na `bedrock-runtime`.
 */
final readonly class BedrockDriver implements Driver
{
    public function name(): string
    {
        return 'bedrock';
    }

    public function model(): Model
    {
        $apiKey = Config::get('ai.bedrock.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw ModelFailed::because('Chybí Bedrock API klíč (AWS_BEARER_TOKEN_BEDROCK).');
        }

        $effort = Config::get('ai.effort');
        $baseUrl = Config::get('ai.bedrock.base_url');
        $region = Config::string('ai.bedrock.region');

        return new ProviderModel(
            'Bedrock',
            new AnthropicTranslator(
                model: Config::string('ai.model'),
                maxTokens: Config::integer('ai.max_tokens'),
                effort: is_string($effort) && $effort !== '' ? $effort : null,
                images: new Images(Storage::disk(Config::string('ai.images.disk'))),
            ),
            new BedrockTransport(
                baseUrl: is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : "https://bedrock-runtime.{$region}.amazonaws.com/anthropic",
                apiKey: $apiKey,
                timeout: Config::integer('ai.bedrock.timeout'),
                connectTimeout: Config::integer('ai.bedrock.connect_timeout'),
                // Odpověď se streamuje: nejdelší ticho mezi dvěma kusy streamu.
                readTimeout: Config::integer('ai.bedrock.read_timeout'),
                maxRetries: Config::integer('ai.bedrock.max_retries'),
            ),
        );
    }
}
