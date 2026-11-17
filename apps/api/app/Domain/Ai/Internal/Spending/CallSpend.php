<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Prompt;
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
     * Režim útraty zdroje, jehož jméno se do `company_spend_days.mode` nevejde ({@see self::MODE_LENGTH}):
     * útrata se tím neztratí, jen se nerozpadne.
     */
    public const string UNATTRIBUTED_MODE = 'unattributed';

    /** Šířka sloupce `company_spend_days.mode`: delší hodnota by zápis útraty shodila. */
    private const int MODE_LENGTH = 32;

    /**
     * @param  string  $mode  režim útraty: režim tahu, mimo tah účel volání ({@see self::modeOf()})
     */
    public function __construct(
        public int $costMicroUsd,
        public bool $estimated,
        public bool $unknownUsage,
        public bool $unpricedModel,
        public string $mode,
    ) {}

    public static function of(CallMeasurement $call, Pricing $pricing, Prompt $prompt): self
    {
        $usage = self::knownUsage($call);
        $estimate = $call->costMicroUsd === null && $usage !== null ? $pricing->estimateMicroUsd($usage) : null;

        return new self(
            costMicroUsd: $call->costMicroUsd ?? $estimate ?? 0,
            estimated: $estimate !== null,
            unknownUsage: $usage === null,
            unpricedModel: ! $pricing->lists($call->model),
            mode: self::modeOf($prompt),
        );
    }

    /**
     * Pod čím se útrata volání sčítá (#1135): v tahu režim, který nese prompt (hodnotu dává modul režimu),
     * mimo tah účel volání (karanténa, souhrn, kontrola tvrzení …). Každý zdroj volání má tak jednu hodnotu
     * a stropy dál sčítají všechny dohromady.
     */
    private static function modeOf(Prompt $prompt): string
    {
        $mode = $prompt->mode ?? $prompt->purpose;

        return mb_strlen($mode) <= self::MODE_LENGTH ? $mode : self::UNATTRIBUTED_MODE;
    }

    private static function knownUsage(CallMeasurement $call): ?Usage
    {
        $usage = $call->usage();
        $tokens = $usage === null ? 0 : $usage->inputTokens + $usage->outputTokens + $usage->cacheReadTokens + $usage->cacheWriteShortTokens + $usage->cacheWriteLongTokens;

        return $call->received() !== null && $tokens === 0 ? null : $usage;
    }
}
