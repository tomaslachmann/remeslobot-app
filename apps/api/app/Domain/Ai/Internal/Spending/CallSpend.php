<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Internal\Recording\Pricing;

/**
 * Co jedno volání modelu přičte k útratě firmy. Cenu záznamu volání bere beze změny, i částečnou
 * z přerušeného streamu (#206). Volání s usage bez ceny (model mimo ceník) se započte odhadem.
 * Volání bez usage se odhadnout nedá: v součtu je nula a pozná se počítadlem.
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
        $usage = $call->usage();
        $estimate = $call->costMicroUsd === null && $usage !== null ? $pricing->estimateMicroUsd($usage) : null;

        return new self(
            costMicroUsd: $call->costMicroUsd ?? $estimate ?? 0,
            estimated: $estimate !== null,
            unknownUsage: $usage === null,
            unpricedModel: ! $pricing->lists($call->model),
        );
    }
}
