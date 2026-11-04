<?php

namespace App\Domain\Ai\Internal\Transport\Azure;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\OpenAiResponses\OpenAiTranslator;
use App\Domain\Ai\Internal\OpenAiResponses\ReasoningModes;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Transport\Http\StreamingHttpTransport;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

/** Azure OpenAI v1 Responses; zdroj a region určuje nasazení v Azure. */
final readonly class AzureDriver implements Driver
{
    public function name(): string
    {
        return 'azure';
    }

    public function model(): Model
    {
        $key = Config::get('ai.azure.api_key');
        $endpoint = Config::get('ai.azure.endpoint');
        $deployment = Config::get('ai.azure.deployment');
        if (! is_string($key) || $key === '' || ! is_string($endpoint) || $endpoint === '' || ! is_string($deployment) || $deployment === '') {
            throw ModelFailed::because('Azure eval potřebuje AZURE_OPENAI_API_KEY, AZURE_OPENAI_ENDPOINT a AZURE_OPENAI_DEPLOYMENT.');
        }
        $host = parse_url($endpoint, PHP_URL_HOST);
        if (parse_url($endpoint, PHP_URL_SCHEME) !== 'https' || ! is_string($host) || ! preg_match('/\\.(openai\\.azure\\.com|services\\.ai\\.azure\\.com)$/i', $host) || parse_url($endpoint, PHP_URL_QUERY) !== null || parse_url($endpoint, PHP_URL_USER) !== null || ! in_array(parse_url($endpoint, PHP_URL_PATH), [null, '/'], true) || parse_url($endpoint, PHP_URL_FRAGMENT) !== null || parse_url($endpoint, PHP_URL_PORT) !== null) {
            throw ModelFailed::because('AZURE_OPENAI_ENDPOINT musí být HTTPS adresa zdroje Azure.');
        }

        return new ProviderModel('Azure', new OpenAiTranslator(Config::string('ai.model'), Config::integer('ai.max_tokens'), new Images(Storage::disk(Config::string('ai.images.disk'))), $deployment), new StreamingHttpTransport(
            rtrim($endpoint, '/').'/openai/v1', new ApiKey($key), Config::integer('ai.azure.timeout'), Config::integer('ai.azure.connect_timeout'), Config::integer('ai.azure.read_timeout'), Config::integer('ai.azure.max_retries'),
        ));
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort): void
    {
        ReasoningModes::param(Config::string('ai.model'), $thinking, $effort);
    }
}
