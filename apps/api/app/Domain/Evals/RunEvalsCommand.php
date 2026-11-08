<?php

namespace App\Domain\Evals;

use App\Domain\Ai\Calls\MicroUsd;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\LabelledSet;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\Isolation\EvalDatabase;
use App\Domain\Evals\Running\Isolation\Isolation;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Domain\Evals\Running\MarkdownSummary;
use App\Domain\Evals\Running\Money;
use App\Domain\Evals\Running\SuiteReport;
use App\Domain\Evals\Running\SuiteRunner;
use App\Support\Logging\SafeLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Spouštěč eval sady. Volá skutečný model, takže stojí peníze: běží jen ručně, lokálně nebo přes
 * `workflow_dispatch` (`.github/workflows/evals.yml`), v rozpočtu schváleném zakladatelem.
 *
 * Běží jen nad vlastní databází a nikdy v produkci ({@see EvalDatabase}); firmy běhů v ní
 * zůstávají. Po dobu sady nic neodejde ven ani nezůstane pro workery ({@see Isolation}).
 */
final class RunEvalsCommand extends Command
{
    protected $signature = 'evals:run
        {--model= : ID modelu místo ai.model z konfigurace}
        {--case=* : pustit jen tyto případy (id, v jedné hodnotě i víc oddělených čárkou)}
        {--path= : složka s případy místo ai.evals.cases}
        {--repeat=1 : kolikrát pustit každý případ (k pro pass^k)}
        {--max-cost= : měkký strop útraty sady v USD (odhad před každým voláním; překročit ho může poslední volání, tvrdý strop je limit účtu)}
        {--export-judgments : uložit JSON posuzovaných odpovědí vedle reportu}
        {--labelled-set= : místo případů posoudit starými soudci položky označené sady (běh B #568, TODO(#569))}
        {--markdown= : soubor, na jehož konec se připíše souhrn v Markdownu (CI)}';

    protected $description = 'Pustí eval sadu proti modelu z konfigurace a uloží report s úspěšností pass^k a cenou.';

    // TODO(#569): `LabelledSet $labelled` a větev `--labelled-set` (běh B #568) se po přepnutí smažou.
    public function handle(CaseLoader $loader, LabelledSet $labelled, SuiteRunner $runner, EvalDatabase $database, Isolation $isolation, ChangeSentenceModel $sentence, JudgmentExport $judgments): int
    {
        $refusal = $database->refusal();
        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }
        $model = $this->option('model');
        if (is_string($model) && $model !== '') {
            Config::set('ai.model', $model);
        }
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : Config::string('ai.evals.cases');
        $set = $this->option('labelled-set'); // TODO(#569)

        try {
            [$repeat, $limit] = [$this->repeat(), $this->limit()];
            // TODO(#569): běh B posoudí celou sadu jednou, opakování by útratu násobilo.
            if (is_string($set) && ($this->option('case') !== [] || $this->option('path') !== null || $repeat !== 1)) {
                throw new InvalidArgumentException('`--labelled-set` posoudí celou sadu jednou: `--case`, `--path` ani `--repeat` jiné než 1 s ním nejdou.');
            }
            $cases = is_string($set) ? $labelled->load($set) : $loader->load($path, $this->selectedCases());
            $target = self::target($cases, $repeat);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        if ($cases === []) {
            $this->components->error("Žádné případy v {$path}.");

            return self::FAILURE;
        }

        $modelId = Config::string('ai.model');
        $models = self::models($sentence);
        $this->components->info(sprintf('Eval sada: %d případů × %d %s (%s)%s.', count($cases), $repeat, $target, Config::string('ai.driver'), $limit === null ? '' : ', měkký strop '.MicroUsd::format($limit).' USD'));
        $this->line(sprintf('Věta: %s (%s, %s), soudce věty: %s, soudce rozhovoru: %s.', $models['sentence_model'], $models['sentence_thinking'], $models['sentence_effort'] ?? 'výchozí úsilí', $models['sentence_judge_model'], $models['conversation_judge_model']));

        $startedAt = now()->toIso8601String();
        $export = $this->option('export-judgments') === true;
        if ($export) {
            $judgments->start($cases, $repeat);
        }
        try {
            $report = $isolation->during(fn () => $runner->run($cases, $repeat, new CallLedger($limit)));
        } catch (UnsupportedModeSettings $e) {
            $heading = 'Eval sada odmítnuta před prvním voláním modelu.';
            $this->components->error($heading);
            $this->line($e->getMessage());
            $this->appendMarkdown("\n### {$heading}\n\n{$e->getMessage()}\n");

            return self::FAILURE;
        } finally {
            if (! isset($report)) {
                $judgments->reset();
            }
        }

        try {
            $this->printReport($report);
            $reportPath = $this->writeReport($report, $modelId, $models, $startedAt, $limit);
            $warning = $export ? $this->writeJudgments($judgments, substr($reportPath, 0, -5).'.judgments.json') : '';
            $this->appendMarkdown(MarkdownSummary::of($report, $modelId).$warning);
        } finally {
            $judgments->reset();
        }

        return $report->passed() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Proti čemu sada běží: model z konfigurace, nebo varianty případů, které si model určí samy.
     *
     * @param  list<EvalCase>  $cases
     */
    private static function target(array $cases, int $repeat): string
    {
        $variants = array_values(array_unique(array_merge(...array_map(fn (EvalCase $case) => $case->variants(), $cases))));
        if ($variants === []) {
            return 'proti '.Config::string('ai.model');
        }
        $outputs = array_sum(array_map(fn (EvalCase $case) => max(1, count($case->variants())), $cases)) * $repeat;

        return sprintf('× %d variant (%s) = %d vět', count($variants), implode(', ', $variants), $outputs);
    }

    /**
     * Modely úkolů, které neběží na `ai.model`: věta má vlastní konfiguraci a soudce věty je pevný.
     * Případ s `compare: true` má model věty podle varianty (`details.variants`).
     *
     * @return array{sentence_model: string, sentence_thinking: string, sentence_effort: ?string, sentence_judge_model: string, conversation_judge_model: string}
     */
    private static function models(ChangeSentenceModel $sentence): array
    {
        return [
            'sentence_model' => $sentence->id(),
            'sentence_thinking' => $sentence->thinking()->value,
            'sentence_effort' => $sentence->effort()?->value,
            'sentence_judge_model' => Config::string('ai.evals.change_sentence_judge.model'),
            'conversation_judge_model' => Config::string('ai.model'),
        ];
    }

    private function repeat(): int
    {
        $repeat = $this->option('repeat');

        return is_string($repeat) && ctype_digit($repeat) && (int) $repeat > 0
            ? (int) $repeat
            : throw new InvalidArgumentException('`--repeat` má být kladné celé číslo.');
    }

    private function limit(): ?int
    {
        $limit = $this->option('max-cost');

        return is_string($limit) && $limit !== '' ? Money::microUsd($limit) : null;
    }

    /**
     * Id vybraných případů; prázdné pole (`--case` vynechané) = všechny. Prázdné id se odmítne:
     * překlep ve výběru nesmí pustit celou placenou sadu.
     *
     * @return list<string>
     */
    private function selectedCases(): array
    {
        /** @var list<string|null> $values `--case` bez hodnoty dá `null` */
        $values = $this->option('case');
        $ids = array_map(trim(...), array_merge(...array_map(fn (?string $value) => explode(',', (string) $value), $values)));

        return in_array('', $ids, true)
            ? throw new InvalidArgumentException('`--case` obsahuje prázdné id.')
            : $ids;
    }

    private function printReport(SuiteReport $report): void
    {
        $this->table(
            ['Případ', 'pass^k', 'Prošlo', 'Cena USD', 'Důvody'],
            array_map(fn (array $case) => [
                $case['id'],
                $case['pass_k'] === null ? 'nedoběhl' : ($case['pass_k'] ? 'ano' : 'ne'),
                "{$case['passed_runs']}/{$case['runs']}",
                $case['cost_microusd'] === null ? '?' : MicroUsd::format($case['cost_microusd']),
                implode('; ', array_unique(array_merge(...array_column($case['results'], 'failures')))) ?: '',
            ], $report->cases()),
        );
        $summary = $report->summary();
        $this->line(sprintf(
            'pass^%d: %d z %d případů, pass@1: %s, utraceno %s USD.',
            $summary['k'], $summary['cases_pass_k'], $summary['cases'], $summary['pass_1'] ?? '–',
            $report->spentMicroUsd === null ? '?' : MicroUsd::format($report->spentMicroUsd),
        ));

        if ($report->stopped !== null) {
            $this->components->error("Sada skončila dřív: {$report->stopped}");
        }
    }

    /**
     * Report a vedle něj export volání modelu běhů (`*.model-calls.json`): v CI jdou oba do
     * artefaktu `eval-report` se stejnou retencí. Databáze evalu po běhu v CI zmizí, export
     * proto nese celý request i response.
     *
     * @param  array<string, string|null>  $models
     */
    private function writeReport(SuiteReport $report, string $modelId, array $models, string $startedAt, ?int $limit): string
    {
        $dir = Config::string('ai.evals.reports');
        File::ensureDirectoryExists($dir);
        $name = now()->format('Ymd-His').'-'.Str::slug($modelId);
        [$file, $calls] = ["{$dir}/{$name}.json", "{$name}.model-calls.json"];

        File::put($file, self::json([
            'model' => $modelId,
            ...$models,
            'driver' => Config::string('ai.driver'),
            'started_at' => $startedAt,
            'repeat' => $report->repeat,
            'max_cost_microusd' => $limit,
            'stopped' => $report->stopped,
            'interrupted' => $report->interrupted(),
            'spent_microusd' => $report->spentMicroUsd,
            'model_calls_file' => $calls,
            'summary' => $report->summary(),
            'cases' => $report->cases(),
        ]));
        File::put("{$dir}/{$calls}", self::json(['report' => basename($file), 'model' => $modelId, 'runs' => $report->calls]));
        $this->line("Report: {$file}");
        $this->line("Volání modelu: {$dir}/{$calls}");

        return $file;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private function writeJudgments(JudgmentExport $judgments, string $target): string
    {
        $temporary = null;
        try {
            $temporary = @tempnam(dirname($target), '.judgments-');
            if ($temporary === false || dirname($temporary) !== realpath(dirname($target))) {
                throw new RuntimeException('Dočasný soubor exportu nejde vytvořit ve složce reportu.');
            }
            $json = self::json($judgments->document());
            if (file_put_contents($temporary, $json) !== strlen($json) || ! rename($temporary, $target)) {
                throw new RuntimeException('Soubor s podklady nejde zapsat.');
            }
            $this->line("Podklady pro posouzení: {$target}");

            return '';
        } catch (Throwable $e) {
            $message = 'Export podkladů pro posouzení se nepodařilo zapsat.';
            SafeLog::warning($message, ['path' => $target, 'error_type' => $e::class]);
            $this->components->warn($message);

            return "\n> {$message}\n";
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function appendMarkdown(string $markdown): void
    {
        $target = $this->option('markdown');

        if (is_string($target) && $target !== '') {
            File::append($target, $markdown);
        }
    }
}
