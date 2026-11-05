<?php

namespace App\Domain\Ai\Internal\Transport\Mistral;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\ChatCompletions\ChatTranslator;
use App\Domain\Ai\Internal\ChatCompletions\ReasoningModes;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\ProviderModel;
use App\Domain\Ai\Internal\Transport\Http\ProviderServices;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use Illuminate\Support\Facades\Config;

/** Mistral přes regionální EU endpoint pro eval. */
final readonly class MistralDriver implements Driver
{
    public function name(): string
    {
        return 'mistral';
    }

    public function model(?string $id = null): Model
    {
        $key = Config::get('ai.mistral.api_key');
        if (! is_string($key) || $key === '') {
            throw ModelFailed::because('Chybí MISTRAL_API_KEY.');
        }
        // K8: eval komunikace s Mistralem musí zůstat v EU.
        $url = 'https://api.eu.mistral.ai';

        return new ProviderModel('Mistral', new ChatTranslator($id ?? Config::string('ai.model'), Config::integer('ai.max_tokens'), Images::fromConfig()), ProviderServices::transport(
            'mistral', $url, new ApiKey($key),
        ));
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort, ?string $id = null): void
    {
        ReasoningModes::param($id ?? Config::string('ai.model'), $thinking, $effort);
    }
}
