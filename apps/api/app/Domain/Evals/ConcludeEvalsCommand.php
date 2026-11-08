<?php

namespace App\Domain\Evals;

use App\Domain\Evals\Running\Conclusion\Conclusion;
use App\Domain\Evals\Running\Conclusion\JudgeVerdicts;
use App\Domain\Evals\Running\MarkdownSummary;
use App\Domain\Evals\Running\SuiteReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Závěr eval sady (ADR 0045, #569): doplní do reportu z `evals:run` verdikty soudce a spočítá
 * pass^k. Nikam nevolá a nesahá do databáze, klíč k OpenAI ani k Anthropicu nepotřebuje.
 * Chybějící verdikt nebo report je „neposouzeno“ a příkaz skončí chybou, nikdy tichý úspěch.
 */
final class ConcludeEvalsCommand extends Command
{
    protected $signature = 'evals:conclude
        {report : report z evals:run (prázdné = report nevznikl)}
        {verdicts : sol-verdicts.json od soudce (prázdné = soudce nedoběhl)}
        {--markdown= : soubor, na jehož konec se připíše souhrn v Markdownu (CI)}';

    protected $description = 'Doplní do reportu evalů verdikty soudce a spočítá pass^k.';

    public function handle(Conclusion $conclusion): int
    {
        $path = (string) $this->argument('report');
        $document = self::document($path);
        if ($document === null) {
            return $this->notConcluded('report evalů chybí, nejde přečíst nebo má neznámý tvar');
        }
        try {
            $verdicts = JudgeVerdicts::read((string) $this->argument('verdicts'), basename(SuiteReport::judgmentsFile($path)));
            $report = $conclusion->of($document, $verdicts);
            $summary = $report->summary();
            $model = is_string($document['model'] ?? null) ? $document['model'] : '?';
            $markdown = MarkdownSummary::of($report, $model, $verdicts);
            $target = substr($path, 0, -strlen('.json')).'.concluded.json';
            File::put($target, SuiteReport::json([
                ...$document,
                'judge' => ['model' => $verdicts->model, 'openai_cost_usd' => $verdicts->spendUsd, 'missing' => $verdicts->missing],
                'summary' => $summary,
                'cases' => $report->cases(),
            ]));
            MarkdownSummary::append($this->option('markdown'), $markdown);
            $this->line(sprintf('pass^%d: %d z %d případů, neposouzeno %d. Závěr: %s', $summary['k'], $summary['cases_pass_k'], $summary['cases'], $summary['not_judged'], $target));

            return $report->passed() ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            return $this->notConcluded('report evalů má neznámý tvar nebo nejde zapsat závěr ('.class_basename($e).')');
        }
    }

    /** Report bez výsledku: do souhrnu „neposouzeno“ a chyba, stejně jako chybějící verdikty. */
    private function notConcluded(string $reason): int
    {
        $text = "**Neposouzeno:** {$reason}. Nic z toho není úspěch.";
        $this->components->error($text);
        MarkdownSummary::append($this->option('markdown'), "\n## Eval sada: neposouzeno\n\n{$text}\n");

        return self::FAILURE;
    }

    /** @return array<string, mixed>|null */
    private static function document(string $path): ?array
    {
        if ($path === '' || ! is_file($path) || ! str_ends_with($path, '.json')) {
            return null;
        }
        try {
            /** @var array<string, mixed>|null $document */
            $document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
        if (! is_array($document) || ! is_array($document['cases'] ?? null) || $document['cases'] === []) {
            return null;
        }

        return is_int($document['repeat'] ?? null) && $document['repeat'] > 0 ? $document : null;
    }
}
