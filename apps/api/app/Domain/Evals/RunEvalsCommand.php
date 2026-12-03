<?php

namespace App\Domain\Evals;

use App\Domain\Ai\Calls\MicroUsd;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\Isolation\EvalDatabase;
use App\Domain\Evals\Running\Isolation\Isolation;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Domain\Evals\Running\MarkdownSummary;
use App\Domain\Evals\Running\Money;
use App\Domain\Evals\Running\SuiteReport;
use App\Domain\Evals\Running\SuiteRunner;
use App\Domain\Quarantine\ModelQuarantine;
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
        {--model= : ID modelu místo ai.model z konfigurace, pro tahy všech režimů i místo jejich vlastních modelů}
        {--thinking= : přemýšlení modelu tahu ve všech režimech (off | minimal | adaptive; prázdné = jako v aplikaci)}
        {--effort= : úsilí modelu tahu ve všech režimech (low … max; prázdné = jako v aplikaci)}
        {--case=* : pustit jen tyto případy (id, v jedné hodnotě i víc oddělených čárkou)}
        {--path= : složka s případy místo ai.evals.cases}
        {--repeat=1 : kolikrát pustit každý případ (k pro pass^k)}
        {--max-cost= : měkký strop útraty sady v USD (odhad před každým voláním; překročit ho může poslední volání, tvrdý strop je limit účtu)}
        {--markdown= : soubor, na jehož konec se připíše souhrn v Markdownu (CI)}';

    /** Sada doběhla bez selhání, o výsledku rozhodne soudce: červený job znamená jen skutečné selhání. */
    public const int AWAITING_JUDGE = 3;

    protected $description = 'Pustí eval sadu proti modelu z konfigurace a uloží report s úspěšností pass^k a cenou.';

    public function handle(CaseLoader $loader, SuiteRunner $runner, EvalDatabase $database, Isolation $isolation, ChangeSentenceModel $sentence, ModelQuarantine $quarantine, TurnModes $turnModes, JudgmentExport $judgments): int
    {
        try {
            return $this->runSuite($loader, $runner, $database, $isolation, $sentence, $quarantine, $turnModes, $judgments);
        } finally {
            $turnModes->override(null, null);
        }
    }

    private function runSuite(CaseLoader $loader, SuiteRunner $runner, EvalDatabase $database, Isolation $isolation, ChangeSentenceModel $sentence, ModelQuarantine $quarantine, TurnModes $turnModes, JudgmentExport $judgments): int
    {
        $refusal = $database->refusal();
        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }
        $model = $this->option('model');
        $model = is_string($model) && $model !== '' ? $model : null;
        Config::set('ai.model', $model ?? Config::string('ai.model'));
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : Config::string('ai.evals.cases');

        try {
            [$repeat, $limit] = [$this->repeat(), $this->limit()];
            $turnModes->override(Thinking::fromConfig($this->option('thinking'), '--thinking'), Effort::fromConfig($this->option('effort'), '--effort'), $model);
            $cases = $loader->load($path, $this->selectedCases());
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
        $models = self::models($sentence, $quarantine, $turnModes);
        $this->components->info(sprintf('Eval sada: %d případů × %d %s (%s)%s.', count($cases), $repeat, $target, Config::string('ai.driver'), $limit === null ? '' : ', měkký strop '.MicroUsd::format($limit).' USD'));
        $this->line(sprintf('Tah: %s (%s).', $modelId, MarkdownSummary::turn($models)));
        $this->line(sprintf('Věta: %s (%s, %s).', $models['sentence_model'], $models['sentence_thinking'], $models['sentence_effort'] ?? 'výchozí úsilí'));
        $this->line(sprintf('Karanténa: %s (%s, %s).', $models['quarantine_model'], $models['quarantine_thinking'] ?? 'výchozí přemýšlení', $models['quarantine_effort'] ?? 'výchozí úsilí'));

        $startedAt = now()->toIso8601String();
        $judgments->start($cases, $repeat);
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
            $warning = $this->writeJudgments($judgments, SuiteReport::judgmentsFile($reportPath));
            $this->appendMarkdown(MarkdownSummary::of($report, $modelId, turn: MarkdownSummary::turn($models)).$warning);
        } finally {
            $judgments->reset();
        }

        return match (true) {
            $warning !== '' => self::FAILURE,
            $report->passed() => self::SUCCESS,
            $report->awaitsJudge() => self::AWAITING_JUDGE,
            default => self::FAILURE,
        };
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
     * Model věty, ta neběží na `ai.model`, ale má vlastní konfiguraci.
     * Případ s `compare: true` má model věty podle varianty (`details.variants`).
     *
     * Tah: přepsání z `--thinking` a `--effort`, `null` = podle režimu; režimy s vlastním modelem (bez `--model`). Karanténa (#105) má vlastní model; v běhu jím jde jen hraná zpráva zákazníka, seed má pevný výsledek.
     *
     * @return array{turn_thinking: ?string, turn_effort: ?string, turn_mode_models: ?string, sentence_model: string, sentence_thinking: string, sentence_effort: ?string, quarantine_model: string, quarantine_thinking: ?string, quarantine_effort: ?string}
     */
    private static function models(ChangeSentenceModel $sentence, ModelQuarantine $quarantine, TurnModes $turnModes): array
    {
        $settings = $quarantine->settings();

        return [
            'turn_thinking' => $turnModes->thinkingOverride()?->value,
            'turn_effort' => $turnModes->effortOverride()?->value,
            'turn_mode_models' => MarkdownSummary::modeModels($turnModes->ownModels()),
            'sentence_model' => $sentence->id(),
            'sentence_thinking' => $sentence->thinking()->value,
            'sentence_effort' => $sentence->effort()?->value,
            'quarantine_model' => $settings['model'],
            'quarantine_thinking' => $settings['thinking'],
            'quarantine_effort' => $settings['effort'],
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
                $report->passKText($case),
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

        File::put($file, SuiteReport::json([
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
        File::put("{$dir}/{$calls}", SuiteReport::json(['report' => basename($file), 'model' => $modelId, 'runs' => $report->calls]));
        $this->line("Report: {$file}");
        $this->line("Volání modelu: {$dir}/{$calls}");

        return $file;
    }

    private function writeJudgments(JudgmentExport $judgments, string $target): string
    {
        $temporary = null;
        try {
            $temporary = @tempnam(dirname($target), '.judgments-');
            if ($temporary === false || dirname($temporary) !== realpath(dirname($target))) {
                throw new RuntimeException('Dočasný soubor exportu nejde vytvořit ve složce reportu.');
            }
            $json = SuiteReport::json($judgments->document());
            if (file_put_contents($temporary, $json) !== strlen($json) || ! rename($temporary, $target)) {
                throw new RuntimeException('Soubor s podklady nejde zapsat.');
            }
            $this->line("Podklady pro posouzení: {$target}");

            return '';
        } catch (Throwable $e) {
            $message = 'Export podkladů pro posouzení se nepodařilo zapsat, běh nejde posoudit.';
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
        MarkdownSummary::append($this->option('markdown'), $markdown);
    }
}
