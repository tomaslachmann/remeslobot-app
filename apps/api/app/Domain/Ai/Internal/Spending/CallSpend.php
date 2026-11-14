<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Usage;

/**
 * Co jedno volání modelu přičte k útratě firmy. Cenu záznamu volání bere beze změny, i částečnou
 * z přerušeného streamu (#206). Volání s usage bez ceny (model mimo ceník) se započte odhadem.
 * Volání bez usage se odhadnout nedá: v součtu je nula a pozná se počítadlem. Totéž platí pro
 * dokončenou odpověď s nulou všech tokenů: poskytovatel usage neposlal, zadarmo nebyla. Záznam
 * volání má pak dál `usage_state` `complete`: ten říká, že odpověď doběhla, agregát že tokeny neznáme.
 */
final readonly class CallSpend
{
    /**
     * Režim útraty, dokud záznam volání režim tahu nezná.
     *
     * TODO(#196): režim tahu do záznamu volání, ať se útrata rozpadá po režimech.
     */
    public const string UNATTRIBUTED_MODE = 'unattributed';

    public function __construct(
        public int $costMicroUsd,
        public bool $estimated,
        public bool $unknownUsage,
        public bool $unpricedModel,
        public string $mode = self::UNATTRIBUTED_MODE,
    ) {}

    public static function of(CallMeasurement $call, Pricing $pricing): self
    {
        $usage = self::knownUsage($call);
        $estimate = $call->costMicroUsd === null && $usage !== null ? $pricing->estimateMicroUsd($usage) : null;

        return new self(
            costMicroUsd: $call->costMicroUsd ?? $estimate ?? 0,
            estimated: $estimate !== null,
            unknownUsage: $usage === null,
            unpricedModel: ! $pricing->lists($call->model),
        );
    }

    private static function knownUsage(CallMeasurement $call): ?Usage
    {
        $usage = $call->usage();
        $tokens = $usage === null ? 0 : $usage->inputTokens + $usage->outputTokens + $usage->cacheReadTokens + $usage->cacheWriteShortTokens + $usage->cacheWriteLongTokens;

        return $call->received() !== null && $tokens === 0 ? null : $usage;
    }
}
