<?php

namespace App\Domain\Ai\Spending;

use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Spending\CallSpend;
use App\Domain\Ai\Internal\Spending\CompanySpendDay;
use App\Domain\Ai\Usage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Útrata za syntézu (#2446) patří do stejného měsíčního součtu jako tahy. Jen pro důvěryhodný
 * záznam služby voice, bez textu a zvuku. Opakované doručení musí zachovat ID a čas pokusu.
 * Nové přečtení téže věty je nový placený pokus, ID záznamu rozhovoru proto nestačí.
 */
final readonly class SpeechSpend
{
    public function __construct(private Pricing $pricing) {}

    public function record(string $companyId, string $callId, DateTimeImmutable $occurredAt, string $model, int $textTokens, int $audioTokens): void
    {
        if (! Str::isUuid($callId) || $textTokens < 0 || $audioTokens < 0) {
            throw new InvalidArgumentException('Neplatné ID nebo počty tokenů syntézy.');
        }
        if (! $this->pricing->pricesSpeech($model)) {
            throw new InvalidArgumentException('Model nemá cenu pro syntézu řeči.');
        }

        $usage = new Usage(inputTokens: $textTokens, outputTokens: $audioTokens);
        $spend = new CallSpend(
            costMicroUsd: $this->pricing->microUsd($model, $usage, $occurredAt) ?? throw new InvalidArgumentException('Chybí cena řeči.'),
            estimated: false,
            unknownUsage: $textTokens === 0 && $audioTokens === 0,
            unpricedModel: false,
            mode: 'speech',
        );

        CompanyContext::run($companyId, fn () => CompanySpendDay::add($spend, $occurredAt->format(DATE_ATOM), $callId), Connections::LOG);
    }
}
