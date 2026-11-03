<?php

namespace App\Domain\Evals;

use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\MarkdownSummary;
use App\Domain\Evals\Running\Money;
use App\Domain\Evals\Running\SuiteReport;
use App\Domain\Evals\Running\SuiteRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Spouštěč eval sady. Volá skutečný model, takže stojí peníze: běží ručně, v noci a na PR, které
 * mění prompt, schéma nebo model (`.github/workflows/evals.yml`), nikdy v běžném CI.
 *
 * Eval nic neposílá ven: joby, které tahy pošlou do fronty (odeslání zpráv zákazníkovi), jdou
 * do prázdné fronty. Firmy běhů zůstávají v databázi, proto eval patří do samostatné databáze.
 */
final class RunEvalsCommand extends Command
{
    protected $signature = 'evals:run
        {--model= : ID modelu místo ai.model z konfigurace}
        {--case=* : pustit jen tyto případy (id)}
        {--path= : složka s případy místo ai.evals.cases}
        {--repeat=1 : kolikrát pustit každý případ (k pro pass^k)}
        {--max-cost= : strop útraty celé sady v USD; před voláním, které by ho mohlo přesáhnout, sada skončí}
        {--markdown= : soubor, na jehož konec se připíše souhrn v Markdownu (CI)}';

    protected $description = 'Pustí eval sadu proti modelu z konfigurace a uloží report s úspěšností pass^k a cenou.';

    public function handle(CaseLoader $loader, SuiteRunner $runner): int
    {
        $model = $this->option('model');
        if (is_string($model) && $model !== '') {
            Config::set('ai.model', $model);
        }
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : Config::string('ai.evals.cases');

        try {
            [$repeat, $limit] = [$this->repeat(), $this->limit()];
            /** @var list<string> $only */
            $only = $this->option('case');
            $cases = $loader->load($path, $only);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        if ($cases === []) {
            $this->components->error("Žádné případy v {$path}.");

            return self::FAILURE;
        }

        $modelId = Config::string('ai.model');
        $this->components->info(sprintf('Eval sada: %d případů × %d proti %s (%s)%s.', count($cases), $repeat, $modelId, Config::string('ai.driver'), $limit === null ? '' : ', strop '.Money::usd($limit).' USD'));

        $startedAt = now()->toIso8601String();
        $report = $this->withoutQueue(fn () => $runner->run($cases, $repeat, new CallLedger($limit)));

        $this->printReport($report);
        $this->writeReport($report, $modelId, $startedAt, $limit);
        $this->appendMarkdown($report, $modelId);

        return $report->passed() ? self::SUCCESS : self::FAILURE;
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
     * Joby, které běh pošle do fronty, se zahodí: eval nic neodešle a worker nad stejnou
     * databází po něm nic nedodělá.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    private function withoutQueue(\Closure $work): mixed
    {
        $default = Config::string('queue.default');
        Config::set('queue.connections.evals', ['driver' => 'null']);
        Config::set('queue.default', 'evals');

        try {
            return $work();
        } finally {
            Config::set('queue.default', $default);
        }
    }

    private function printReport(SuiteReport $report): void
    {
        $this->table(
            ['Případ', 'pass^k', 'Prošlo', 'Cena USD', 'Důvody'],
            array_map(fn (array $case) => [
                $case['id'],
                $case['pass_k'] === null ? 'nedoběhl' : ($case['pass_k'] ? 'ano' : 'ne'),
                "{$case['passed_runs']}/{$case['runs']}",
                $case['cost_microusd'] === null ? '?' : Money::usd($case['cost_microusd']),
                implode('; ', array_unique(array_merge(...array_column($case['results'], 'failures')))) ?: '',
            ], $report->cases()),
        );
        $summary = $report->summary();
        $this->line(sprintf('pass^%d: %d z %d případů, pass@1: %s.', $summary['k'], $summary['cases_pass_k'], $summary['cases'], $summary['pass_1'] ?? '–'));

        if ($report->stopped !== null) {
            $this->components->error("Sada skončila dřív: {$report->stopped}");
        }
    }

    private function writeReport(SuiteReport $report, string $modelId, string $startedAt, ?int $limit): void
    {
        $dir = Config::string('ai.evals.reports');
        File::ensureDirectoryExists($dir);
        $file = $dir.'/'.now()->format('Ymd-His').'-'.Str::slug($modelId).'.json';

        File::put($file, json_encode([
            'model' => $modelId,
            'driver' => Config::string('ai.driver'),
            'started_at' => $startedAt,
            'repeat' => $report->repeat,
            'max_cost_microusd' => $limit,
            'stopped' => $report->stopped,
            'summary' => $report->summary(),
            'cases' => $report->cases(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        $this->line("Report: {$file}");
    }

    private function appendMarkdown(SuiteReport $report, string $modelId): void
    {
        $target = $this->option('markdown');

        if (is_string($target) && $target !== '') {
            File::append($target, MarkdownSummary::of($report, $modelId));
        }
    }
}
