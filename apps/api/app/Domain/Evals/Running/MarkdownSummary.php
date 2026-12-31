<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\MicroUsd;
use App\Domain\Evals\Running\Conclusion\JudgeVerdicts;
use Illuminate\Support\Facades\File;

/**
 * Souhrn sady v Markdownu pro shrnutí běhu v CI (`$GITHUB_STEP_SUMMARY`): úspěšnost pass^k,
 * pass@1, útrata celé sady (i běhu, který přerušil rozpočet) a cena započtených běhů po
 * případech. S verdikty soudce (`evals:conclude`) i soudce, „neposouzeno“ a útrata OpenAI.
 * Pod tím měření případů ({@see CaseMeasurements}).
 * Texty odpovědí modelu v něm nejsou (ty jsou jen v reportu).
 */
final class MarkdownSummary
{
    public static function of(SuiteReport $report, string $model, ?JudgeVerdicts $judge = null, ?string $turn = null): string
    {
        $summary = $report->summary();
        $lines = [
            "## Eval sada: {$model}",
            '',
            sprintf(
                '**pass^%d: %d z %d případů** · pass@1 %s · utraceno %s USD',
                $summary['k'], $summary['cases_pass_k'], $summary['cases'],
                self::percent($summary['pass_1']), self::cost($report->spentMicroUsd),
            ),
            ...($turn === null ? [] : ['', "Nastavení tahu: {$turn}"]),
            ...self::judgeLines($summary['awaiting_judge'], $summary['not_judged'], $judge),
        ];

        if ($report->stopped !== null) {
            $lines[] = '';
            $lines[] = "> Sada skončila dřív: {$report->stopped}";
        }
        array_push($lines, '', '| Případ | pass^k | Prošlo běhů | Cena USD | První chyba |', '|---|---|---|---|---|');

        foreach ($report->cases() as $case) {
            $failure = '';
            foreach ($case['results'] as $run) {
                $failure = $run['failures'][0] ?? '';
                if ($failure !== '') {
                    break;
                }
            }
            $lines[] = sprintf(
                '| %s | %s | %d/%d | %s | %s |',
                $case['id'],
                $report->passKText($case),
                $case['passed_runs'], $case['runs'],
                self::cost($case['cost_microusd']),
                str_replace(['|', "\n"], ['\|', ' '], $failure),
            );
        }

        array_push($lines, '', '### Měření (průměr na běh)', '', '| Případ | Volání nástrojů | Nálezy kontroly | Volání modelu | Tokeny vstup | Tokeny výstup | Latence modelu s | Metriky (splněno/posouzeno) |', '|---|---|---|---|---|---|---|---|');
        foreach ($report->cases() as $case) {
            $measured = $case['measurements'];
            $metrics = array_map(fn (string $name, array $metric): string => "{$name} {$metric['held']}/{$metric['judged']}", array_keys($measured['metrics']), $measured['metrics']);
            $lines[] = '| '.implode(' | ', [
                $case['id'], self::number($measured['tools_used']), self::number($measured['check_findings']), self::number($measured['model_calls']), self::number($measured['tokens_in'], 0), self::number($measured['tokens_out'], 0),
                self::number($measured['latency_ms'] === null ? null : $measured['latency_ms'] / 1000), $metrics === [] ? '–' : implode(', ', $metrics),
            ]).' |';
        }
        $totals = CaseMeasurements::totals(array_column($report->cases(), 'measurements'));
        if ($totals !== []) {
            array_push($lines, '', '### Metriky celkem', '', '| Metrika | Splněno/posouzeno | Podíl |', '|---|---|---|');
            foreach ($totals as $name => $metric) {
                $lines[] = "| {$name} | {$metric['held']}/{$metric['judged']} | ".self::percent($metric['held'] / $metric['judged']).' |';
            }
            // Nezastavená odpověď metriku má i bez soudce, takže by podíl bez verdiktů klamal.
            if ($summary['awaiting_judge'] + $summary['not_judged'] > 0) {
                array_push($lines, '', '> Metriky od soudce jsou neúplné: chybí v nich položky bez verdiktu.');
            }
            $runs = array_merge(...array_column($report->cases(), 'results'));
            $unsure = count(array_filter($runs, fn (array $run) => $run['unsure'] ?? false));
            if ($unsure > 0) {
                array_push($lines, '', "> Soudce si nebyl jistý v {$unsure} bězích. Nejistý verdikt se do metriky nepočítá, takže zmenšuje její jmenovatel.");
            }
            foreach (array_unique(array_column($runs, 'judge_note')) as $note) {
                array_push($lines, '', "> {$note}");
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Přemýšlení a úsilí tahu pro výpis a souhrn; `null` = podle režimu. Režimy s vlastním modelem
     * na konci, ať je vidět, že neběžely na modelu sady.
     *
     * @param  array<string, string|null>  $models
     */
    public static function turn(array $models): string
    {
        $own = isset($models['turn_mode_models']) ? "; vlastní model režimu: {$models['turn_mode_models']}" : '';

        return sprintf('%s, %s%s', $models['turn_thinking'] ?? 'přemýšlení podle režimu', $models['turn_effort'] ?? 'úsilí podle režimu', $own);
    }

    /**
     * Režimy s vlastním modelem jako text (`customer: claude-sonnet-5-5`); `null`, když žádný.
     *
     * @param  array<string, string>  $own  jméno režimu => ID modelu
     */
    public static function modeModels(array $own): ?string
    {
        return $own === [] ? null : implode(', ', array_map(fn (string $mode, string $id) => "{$mode}: {$id}", array_keys($own), $own));
    }

    /** Na konec `$target` připíše souhrn; bez cíle nic (lokální běh bez `--markdown`). */
    public static function append(mixed $target, string $markdown): void
    {
        if (is_string($target) && $target !== '') {
            File::append($target, $markdown);
        }
    }

    /**
     * @return list<string>
     */
    private static function judgeLines(int $awaiting, int $notJudged, ?JudgeVerdicts $judge): array
    {
        $lines = [];
        if ($awaiting > 0) {
            array_push($lines, '', "> Čeká na soudce: **{$awaiting}** položek. Nic z toho zatím není úspěch, výsledek je až po `evals:conclude`.");
        }
        if ($judge !== null) {
            array_push($lines, '', sprintf('Soudce: %s · útrata OpenAI %s USD', $judge->model ?? '?', $judge->spendUsd === null ? 'neznámá' : MicroUsd::format((int) round($judge->spendUsd * 1_000_000))));
            if ($notJudged > 0) {
                array_push($lines, '', sprintf('> **Neposouzeno: %d položek%s.** Nic z toho není úspěch.', $notJudged, $judge->missing === null ? '' : " ({$judge->missing})"));
            }
        }

        return $lines;
    }

    private static function percent(?float $ratio): string
    {
        return $ratio === null ? '–' : round($ratio * 100, 1).' %';
    }

    private static function number(?float $value, int $decimals = 1): string
    {
        return $value === null ? '–' : number_format($value, $decimals, ',', ' ');
    }

    private static function cost(?int $microUsd): string
    {
        return $microUsd === null ? '?' : MicroUsd::format($microUsd);
    }
}
