<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Internal\Recording\UsageState;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;

/**
 * Záznam volání modelu ve tvaru řádku `model_calls`: jeden tvar pro zápis ({@see ModelCall::record()}),
 * export do eval reportu i výpis příkazem `model:calls`.
 *
 * Ke čtení (export, výpis) je request a response rozbalený z kanonického JSON a bez tajemství
 * ({@see Secrets}): klíče z konfigurace ani hodnota hlavičky autorizace v něm nejsou, ani když
 * je třeba chyba poskytovatele zopakuje.
 */
final class CallRecord
{
    /**
     * Sloupce záznamu z měření volání: všechno kromě firmy, retence a času (ty doplní zápis
     * a databáze). `request` a `response` jsou kanonický JSON beze změny (obnovuje se z nich
     * tah); chyba je bez tajemství už při zápisu, aby v ní nezůstal klíč, který se pak vymění.
     *
     * @return array<string, mixed>
     */
    public static function columns(Prompt $prompt, CallMeasurement $call): array
    {
        // I odpověď, která se nesmí použít: její tokeny a cena se utratily.
        $reply = $call->received();
        $usage = $call->usage();
        $failure = $call->failure();

        return [
            'purpose' => $prompt->purpose,
            'provider' => $call->provider,
            'model' => $call->model,
            'status' => $failure === null ? 'ok' : 'failed',
            'stop_reason' => $reply?->stopReason->value,
            'request' => Codec::toCanonical($prompt),
            'response' => $reply === null || $call->discardResponse ? null : Codec::toCanonical($reply),
            'error' => $failure === null ? null : Secrets::text($failure->getMessage()),
            'input_tokens' => $usage->inputTokens ?? 0,
            'output_tokens' => $usage->outputTokens ?? 0,
            'cache_read_tokens' => $usage->cacheReadTokens ?? 0,
            'cache_write_short_tokens' => $usage->cacheWriteShortTokens ?? 0,
            'cache_write_long_tokens' => $usage->cacheWriteLongTokens ?? 0,
            'cost_microusd' => $call->costMicroUsd,
            'usage_state' => self::usageState($reply, $usage)->value,
            'latency_ms' => $call->latencyMs,
            'first_text_ms' => $call->firstTextMs,
        ];
    }

    /**
     * Spotřeba je úplná, jen když ji ohlásila dokončená odpověď bez přerušených pokusů: přerušený pokus zná jen
     * poslední ohlášenou.
     */
    private static function usageState(?Reply $reply, ?Usage $usage): UsageState
    {
        return match (true) {
            $usage === null => UsageState::Unknown,
            $reply === null, count($usage->attempts()) > 1 => UsageState::Partial,
            default => UsageState::Complete,
        };
    }

    /**
     * Změřené volání ke čtení: id záznamu (`null`, když se zapsat nepovedlo) a sloupce záznamu.
     *
     * @return array<string, mixed>
     */
    public static function measured(Prompt $prompt, CallMeasurement $call): array
    {
        return self::readable(['id' => $call->recordId, ...self::columns($prompt, $call)]);
    }

    /**
     * Sloupce záznamu (i uloženého řádku) ke čtení: request a response rozbalené, bez tajemství.
     *
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    public static function readable(array $columns): array
    {
        foreach (['request', 'response'] as $canonical) {
            if (is_string($columns[$canonical] ?? null)) {
                $columns[$canonical] = json_decode($columns[$canonical], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return Secrets::redact($columns);
    }
}
