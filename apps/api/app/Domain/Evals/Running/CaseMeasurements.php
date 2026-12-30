<?php

namespace App\Domain\Evals\Running;

/**
 * Měření případu pro srovnání dvou běhů sady (před změnou a po ní): průměr na běh a zbytečná doptání. Nic z toho
 * nerozhoduje, jestli případ prošel. Vstupní tokeny jsou celý prompt, tedy i část čtená z cache a zapsaná do ní; samotné
 * `input_tokens` běhu ji nepočítají. Latence je součet čekání na model, ne čas nástrojů.
 *
 * @phpstan-import-type Run from SuiteReport
 *
 * @phpstan-type Measurements array{tools_used: float|null, model_calls: float|null, tokens_in: float|null, tokens_out: float|null, latency_ms: float|null, needless_questions: int, needless_questions_judged: int}
 */
final class CaseMeasurements
{
    /** Klíč v `details` běhu: zeptala se Bára na to, na co neměla? Zapisuje ho závěr z verdiktu soudce. */
    public const string NEEDLESS_QUESTION = 'needless_question';

    /**
     * @param  list<Run>  $runs
     * @return Measurements
     */
    public static function of(array $runs): array
    {
        $asked = array_values(array_filter(array_map(fn (array $run): mixed => $run['details'][self::NEEDLESS_QUESTION] ?? null, $runs), is_bool(...)));

        return [
            'tools_used' => self::mean($runs, fn (array $run): int => is_array($run['details']['tools_called'] ?? null) ? count($run['details']['tools_called']) : 0),
            'model_calls' => self::mean($runs, fn (array $run): int => $run['model_calls']),
            'tokens_in' => self::mean($runs, fn (array $run): int => $run['input_tokens'] + $run['cache_read_tokens'] + $run['cache_write_tokens']),
            'tokens_out' => self::mean($runs, fn (array $run): int => $run['output_tokens']),
            'latency_ms' => self::mean($runs, fn (array $run): int => $run['latency_ms']),
            'needless_questions' => count(array_filter($asked)),
            'needless_questions_judged' => count($asked),
        ];
    }

    /**
     * Tabulka měření pro souhrn v Markdownu, jeden řádek na případ.
     *
     * @param  array<string, Measurements>  $cases  podle id případu
     * @return list<string>
     */
    public static function markdown(array $cases): array
    {
        $lines = ['### Měření (průměr na běh)', '', '| Případ | Volání nástrojů | Volání modelu | Tokeny vstup | Tokeny výstup | Latence modelu s | Zbytečná doptání |', '|---|---|---|---|---|---|---|'];
        foreach ($cases as $id => $case) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s | %s |',
                $id, self::text($case['tools_used']), self::text($case['model_calls']), self::text($case['tokens_in'], 0), self::text($case['tokens_out'], 0),
                self::text($case['latency_ms'] === null ? null : $case['latency_ms'] / 1000),
                $case['needless_questions_judged'] === 0 ? '–' : "{$case['needless_questions']}/{$case['needless_questions_judged']}",
            );
        }

        return $lines;
    }

    /**
     * @param  list<Run>  $runs
     * @param  callable(Run): int  $value
     */
    private static function mean(array $runs, callable $value): ?float
    {
        return $runs === [] ? null : round(array_sum(array_map($value, $runs)) / count($runs), 1);
    }

    private static function text(?float $value, int $decimals = 1): string
    {
        return $value === null ? '–' : number_format($value, $decimals, ',', ' ');
    }
}
