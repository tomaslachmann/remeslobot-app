<?php

namespace App\Domain\Ai\Internal\Evals;

use App\Domain\Ai\Internal\Pricing;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Spouštěč eval sady. Volá skutečný model, takže stojí peníze: běží jen ručně nebo v noci
 * (`.github/workflows/evals.yml`), nikdy v běžném CI.
 */
final class RunEvalsCommand extends Command
{
    protected $signature = 'evals:run
        {--model= : ID modelu místo ai.model z konfigurace}
        {--case=* : pustit jen tyto případy (id)}
        {--path= : složka s případy místo ai.evals.cases}';

    protected $description = 'Pustí eval sadu proti modelu z konfigurace a uloží report.';

    public function handle(): int
    {
        $model = $this->option('model');
        if (is_string($model) && $model !== '') {
            Config::set('ai.model', $model);
        }

        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : Config::string('ai.evals.cases');

        try {
            $cases = $this->cases($path);
        } catch (InvalidArgumentException|ParseException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($cases === []) {
            $this->components->error("Žádné případy v {$path}.");

            return self::FAILURE;
        }

        $modelId = Config::string('ai.model');
        $driver = Config::string('ai.driver');

        /** @var array<string, array{input: float|int, output: float|int, cache_read: float|int, cache_write: float|int}> $prices */
        $prices = Config::array('ai.prices');

        $this->components->info(sprintf('Eval sada: %d případů proti %s (%s).', count($cases), $modelId, $driver));

        try {
            $runner = new EvalRunner($this->laravel->make(Model::class), new Pricing($prices));
        } catch (ModelFailed $e) {
            $this->components->error('Model nejde sestavit: '.$e->getMessage());

            return self::FAILURE;
        }

        $report = $runner->run($cases, $modelId, $driver);

        $this->table(
            ['Případ', 'Výsledek', 'ms', 'Tokeny', 'Cena µUSD'],
            array_map(fn (array $case) => [
                $case['id'],
                $case['passed'] ? 'prošel' : implode('; ', $case['failures']),
                $case['latency_ms'],
                $case['input_tokens'].' / '.$case['output_tokens'],
                $case['cost_microusd'] ?? '?',
            ], $report['cases']),
        );

        $file = $this->writeReport($report);
        $summary = $report['summary'];

        $this->line(sprintf('Prošlo %d z %d. Report: %s', $summary['passed'], $summary['total'], $file));

        return $summary['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<EvalCase>
     */
    private function cases(string $path): array
    {
        $files = glob(rtrim($path, '/').'/*.{yaml,yml}', GLOB_BRACE) ?: [];
        sort($files);

        $cases = array_map(fn (string $file) => EvalCase::fromFile($file), $files);

        /** @var list<string> $only */
        $only = $this->option('case');
        if ($only !== []) {
            $cases = array_values(array_filter($cases, fn (EvalCase $case) => in_array($case->id, $only, true)));
            $missing = array_diff($only, array_map(fn (EvalCase $case) => $case->id, $cases));

            if ($missing !== []) {
                throw new InvalidArgumentException('Neznámé případy: '.implode(', ', $missing).'.');
            }
        }

        $ids = array_map(fn (EvalCase $case) => $case->id, $cases);
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException('Id případů v eval sadě se opakují.');
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function writeReport(array $report): string
    {
        $dir = Config::string('ai.evals.reports');
        File::ensureDirectoryExists($dir);

        $file = $dir.'/'.now()->format('Ymd-His').'-'.Str::slug(Config::string('ai.model')).'.json';
        File::put($file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        return $file;
    }
}
