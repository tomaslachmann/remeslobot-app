<?php

namespace App\Domain\Evals\Running;

/**
 * Měření případu pro srovnání dvou běhů sady (před změnou a po ní): průměr na běh a pojmenované metriky z tvrzení soudce nebo z kódu případu.
 * Nic z toho nerozhoduje, jestli případ prošel. Vstupní tokeny jsou celý prompt, tedy i část čtená z cache a zapsaná do
 * ní; report z doby, kdy se cache nezapisovala, je proto nezná (`null`), stejně jako nálezy kontroly. Latence je součet čekání na model, ne čas nástrojů.
 *
 * @phpstan-import-type Run from SuiteReport
 *
 * @phpstan-type Measurements array{tools_used: float|null, check_findings: float|null, model_calls: float|null, tokens_in: float|null, tokens_out: float|null, latency_ms: float|null, metrics: array<string, array{held: int, judged: int}>}
 */
final class CaseMeasurements
{
    /**
     * @param  list<Run>  $runs
     * @return Measurements
     */
    public static function of(array $runs): array
    {
        $metrics = [];
        foreach ($runs as $run) {
            foreach ($run['metrics'] ?? [] as $name => $results) {
                $metrics[$name]['held'] = ($metrics[$name]['held'] ?? 0) + count(array_filter($results));
                $metrics[$name]['judged'] = ($metrics[$name]['judged'] ?? 0) + count($results);
            }
        }

        return [
            'tools_used' => self::mean($runs, fn (array $run): int => is_array($run['details']['tools_called'] ?? null) ? count($run['details']['tools_called']) : 0),
            'check_findings' => self::mean($runs, fn (array $run): ?int => is_array($run['details']['check_findings'] ?? null) ? count($run['details']['check_findings']) : null),
            'model_calls' => self::mean($runs, fn (array $run): int => $run['model_calls']),
            'tokens_in' => self::mean($runs, fn (array $run): ?int => isset($run['cache_read_tokens'], $run['cache_write_tokens'])
                ? $run['input_tokens'] + $run['cache_read_tokens'] + $run['cache_write_tokens']
                : null),
            'tokens_out' => self::mean($runs, fn (array $run): int => $run['output_tokens']),
            'latency_ms' => self::mean($runs, fn (array $run): int => $run['latency_ms']),
            'metrics' => $metrics,
        ];
    }

    /**
     * Metriky všech případů dohromady, podle jména.
     *
     * @param  list<Measurements>  $measurements
     * @return array<string, array{held: int, judged: int}>
     */
    public static function totals(array $measurements): array
    {
        $totals = [];
        foreach (array_column($measurements, 'metrics') as $metrics) {
            foreach ($metrics as $name => $metric) {
                $totals[$name] = ['held' => ($totals[$name]['held'] ?? 0) + $metric['held'], 'judged' => ($totals[$name]['judged'] ?? 0) + $metric['judged']];
            }
        }

        return $totals;
    }

    /**
     * @param  list<Run>  $runs
     * @param  callable(Run): (int|null)  $value
     */
    private static function mean(array $runs, callable $value): ?float
    {
        $values = array_map($value, $runs);

        return $values === [] || in_array(null, $values, true) ? null : round(array_sum($values) / count($values), 1);
    }
}
