<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Domain\Ai\Calls\Secrets;
use App\Domain\Ai\ToolResult;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Running\BudgetExhausted;
use App\Support\Logging\SafeLog;
use Closure;
use stdClass;
use Throwable;

/**
 * Stav jednoho exportu, sdílený mezi spouštěčem a oběma soudci pouze po dobu příkazu. Paměť verdiktů
 * běhu ({@see self::captureOnce()}) platí i bez exportu, {@see self::begin()} ji maže v každém běhu.
 */
final class JudgmentExport
{
    public const int FORMAT_VERSION = 1;

    private const string SECRET_NAME = '/(^|_)(key|token|secret|password)$/i';

    /** @var array<string, array{case: string, run: int, status: string}> */
    private array $runs = [];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var array<string, int> */
    private array $indices = [];

    private ?string $current = null;

    private bool $incomplete = false;

    /** @var array<string, array<int, array<int, ToolResult>>> */
    private array $toolResults = [];

    private ?string $variant = null;

    /** @var array<string, mixed> */
    private array $verdicts = [];

    public function __construct(private readonly JudgmentKinds $kinds) {}

    /** @param list<EvalCase> $cases */
    public function start(array $cases, int $repeat): void
    {
        for ($round = 1; $round <= $repeat; $round++) {
            foreach ($cases as $case) {
                $this->runs[self::runKey($case->id(), $round)] = ['case' => $case->id(), 'run' => $round, 'status' => 'not_started'];
            }
        }
    }

    public function begin(string $case, int $round): void
    {
        $key = self::runKey($case, $round);
        $this->current = isset($this->runs[$key]) ? $key : null;
        $this->incomplete = false;
        $this->toolResults = [];
        $this->verdicts = [];
    }

    public function recordToolResult(ToolResult $result, string $turn, int $replySeq, int $index): void
    {
        if ($this->current !== null) {
            $this->toolResults[$turn][$replySeq][$index] = $result;
        }
    }

    private static function runKey(string $case, int $round): string
    {
        return rawurlencode($case).':'.$round;
    }

    public function finish(string $status): void
    {
        if ($this->current !== null) {
            $this->runs[$this->current]['status'] = $status === 'completed' && $this->incomplete ? 'incomplete' : $status;
            $this->current = null;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public function forVariant(string $variant, Closure $work): mixed
    {
        $this->variant = $variant;

        try {
            return $work();
        } finally {
            $this->variant = null;
        }
    }

    /**
     * @template T
     *
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     * @param  Closure(): T  $judge
     * @param  list<string>|null  $shownText  výchozí je shodný s posuzovaným textem
     * @return T
     *
     * @param-immediately-invoked-callable $judge
     */
    public function capture(string $kind, string $companyId, array $claims, array $text, array $context, Closure $judge, ?array $shownText = null): mixed
    {
        $index = $this->add($kind, $companyId, $claims, $text, $context, 'judged', $shownText);

        try {
            $verdict = $judge();
            if ($index !== null) {
                $this->items[$index]['current_verdict'] = $verdict;
            }

            return $verdict;
        } catch (Throwable $e) {
            if ($index !== null) {
                $this->items[$index]['status'] = BudgetExhausted::in($e) === null ? 'failed' : 'budget_exhausted';
                $this->incomplete = true;
            }

            throw $e;
        }
    }

    /**
     * Stejné posouzení (`$key`) se v jednom běhu vyžádá jednou a má jednu položku exportu, i když ho
     * chce víc variant. Další opakování se soudí znovu, jinak by se chyba jednoho verdiktu započítala
     * za všechna. Posouzení, které selhalo, se nepamatuje.
     *
     * @template T
     *
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     * @param  Closure(): T  $judge
     * @param  list<string>|null  $shownText  výchozí je shodný s posuzovaným textem
     * @return T
     *
     * @param-immediately-invoked-callable $judge
     */
    public function captureOnce(string $key, string $kind, string $companyId, array $claims, array $text, array $context, Closure $judge, ?array $shownText = null): mixed
    {
        /** @var T */
        return $this->verdicts[$key] ??= $this->capture($kind, $companyId, $claims, $text, $context, $judge, $shownText);
    }

    /**
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     */
    public function skipped(string $kind, string $companyId, array $claims, array $text, array $context, string $status): void
    {
        if ($this->add($kind, $companyId, $claims, $text, $context, $status) !== null) {
            $this->incomplete = true;
        }
    }

    /**
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     * @param  list<string>|null  $shownText
     */
    private function add(string $kind, string $companyId, array $claims, array $text, array $context, string $status, ?array $shownText = null): ?int
    {
        if ($this->current === null) {
            return null;
        }

        $run = $this->runs[$this->current];
        $prefix = $this->current.':'.$kind.':'.rawurlencode($this->variant ?? '');
        $ordinal = $this->indices[$prefix] = ($this->indices[$prefix] ?? 0) + 1;
        try {
            $evidence = $this->kinds->get($kind)->evidence($companyId, $context);
            /** @var list<array{turn_id: string, reply_seq: int, tool_index: int}> $terminal */
            $terminal = $evidence['terminal_tool_results'] ?? [];
            $evidence['terminal_tool_results'] = array_map(function (array $step): array {
                $result = $this->toolResults[$step['turn_id']][$step['reply_seq']][$step['tool_index']] ?? null;

                return [...$step, 'result' => $result === null ? null : ['kind' => ToolResult::kind(), ...$result->toCanonical()]];
            }, $terminal);
            $evidenceStatus = 'available';
        } catch (Throwable $e) {
            SafeLog::warning('Podklady pro posouzení se nepodařilo načíst.', ['case' => $run['case'], 'kind' => $kind, 'error_type' => $e::class]);
            $evidence = null;
            $evidenceStatus = 'unavailable';
        }

        $this->items[] = [
            'id' => $prefix.':'.$ordinal,
            'case' => $run['case'], 'run' => $run['run'], 'kind' => $kind, 'variant' => $this->variant,
            'status' => $status, 'claims' => $claims, 'text' => $text, 'shown_text' => $shownText ?? $text,
            'current_verdict' => null, 'context' => $context,
            'evidence' => $evidence, 'evidence_status' => $evidenceStatus,
        ];

        return array_key_last($this->items);
    }

    /** @return array{format_version: int, runs: list<array{case: string, run: int, status: string}>, items: list<array<array-key, mixed>>} */
    public function document(): array
    {
        return [
            'format_version' => self::FORMAT_VERSION,
            'runs' => array_values($this->runs),
            'items' => array_map(self::redact(...), $this->items),
        ];
    }

    /** @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function redact(array $value): array
    {
        $safe = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && (in_array(strtolower($key), ['authorization', 'headers', 'signature'], true) || preg_match(self::SECRET_NAME, $key) === 1)) {
                continue;
            }
            $key = is_string($key) ? Secrets::text($key) : $key;
            $safe[$key] = match (true) {
                is_string($item) => Secrets::text($item),
                is_array($item) => self::redact($item),
                $item instanceof stdClass => (object) self::redact((array) $item),
                default => $item,
            };
        }

        return $safe;
    }

    public function reset(): void
    {
        $this->runs = [];
        $this->items = [];
        $this->indices = [];
        $this->current = null;
        $this->incomplete = false;
        $this->variant = null;
        $this->toolResults = [];
        $this->verdicts = [];
    }
}
