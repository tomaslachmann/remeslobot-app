<?php

namespace App\Domain\Ai\Internal\Transport\Mistral;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\ChatCompletions\ChatTranslator;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Transport\Http\StreamingHttpTransport;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

/** Mistral přes regionální EU endpoint pro eval. */
final readonly class MistralDriver implements Driver
{
    public function name(): string
    {
        return 'mistral';
    }

    public function model(): Model
    {
        $key = Config::get('ai.mistral.api_key');
        if (! is_string($key) || $key === '') {
            throw ModelFailed::because('Chybí MISTRAL_API_KEY.');
        }
        $url = Config::string('ai.mistral.base_url');
        if ($url !== 'https://api.eu.mistral.ai') {
            throw ModelFailed::because('Mistral eval vyžaduje regionální EU endpoint.');
        }

        return new ProviderModel('Mistral', new ChatTranslator(Config::string('ai.model'), Config::integer('ai.max_tokens'), new Images(Storage::disk(Config::string('ai.images.disk')))), new StreamingHttpTransport(
            $url, new ApiKey($key), Config::integer('ai.mistral.timeout'), Config::integer('ai.mistral.connect_timeout'), Config::integer('ai.mistral.read_timeout'), Config::integer('ai.mistral.max_retries'),
        ));
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort): void
    {
        ChatTranslator::reasoning(Config::string('ai.model'), $thinking, $effort);
    }
}
