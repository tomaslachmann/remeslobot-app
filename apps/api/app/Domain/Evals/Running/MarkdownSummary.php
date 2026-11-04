<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\MicroUsd;

/**
 * Souhrn sady v Markdownu pro shrnutí běhu v CI (`$GITHUB_STEP_SUMMARY`): úspěšnost pass^k,
 * pass@1, útrata celé sady (i běhu, který přerušil rozpočet) a cena započtených běhů po
 * případech. Texty odpovědí modelu v něm nejsou (ty jsou jen v reportu).
 */
final class MarkdownSummary
{
    public static function of(SuiteReport $report, string $model): string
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
                $case['pass_k'] === null ? 'nedoběhl' : ($case['pass_k'] ? 'ano' : 'ne'),
                $case['passed_runs'], $case['runs'],
                self::cost($case['cost_microusd']),
                str_replace(['|', "\n"], ['\|', ' '], $failure),
            );
        }

        return implode("\n", $lines)."\n";
    }

    private static function percent(?float $ratio): string
    {
        return $ratio === null ? '–' : round($ratio * 100, 1).' %';
    }

    private static function cost(?int $microUsd): string
    {
        return $microUsd === null ? '?' : MicroUsd::format($microUsd);
    }
}
