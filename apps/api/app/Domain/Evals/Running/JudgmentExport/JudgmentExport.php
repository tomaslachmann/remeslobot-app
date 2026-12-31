<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Domain\Ai\Calls\Secrets;
use App\Domain\Ai\ToolResult;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Running\SuiteReport;
use App\Support\Logging\SafeLog;
use Closure;
use LogicException;
use stdClass;
use Throwable;

/**
 * Stav jednoho exportu pro soudce (ADR 0045), sdílený mezi spouštěčem a kontrolami po dobu příkazu.
 *
 * @phpstan-import-type Judgment from SuiteReport
 */
final class JudgmentExport
{
    public const int FORMAT_VERSION = 1;

    private const string SECRET_NAME = '/(^|_)(key|token|secret|password)$/i';

    /** Pole, která na tajemství jen vypadají: identifikátory, podle kterých soudce pozná, čeho se volání nástroje týká. */
    private const array IDENTIFIERS = ['line_key'];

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

    /** @var array<string, string> id položky běhu podle obsahu posouzení */
    private array $itemIds = [];

    /** @var list<Judgment> */
    private array $judgments = [];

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
        $this->itemIds = [];
        $this->judgments = [];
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
            $this->itemIds = [];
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
     * Položka pro soudce a záznam, že běh na ni čeká. Stejné posouzení (`$sameAs`) má v jednom běhu
     * jednu položku a soudce ho posoudí jednou; každá varianta dostane záznam s id té položky.
     *
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     * @param  list<string>|null  $shownText  výchozí je shodný s posuzovaným textem
     * @param  bool  $evidenceNeeded  `false` = soudce důkazy nedostane, export je nese i tak
     */
    public function submit(string $kind, string $companyId, array $claims, array $text, array $context, ?array $shownText = null, ?string $sameAs = null, bool $evidenceNeeded = true): void
    {
        $id = $sameAs === null ? null : ($this->itemIds[$sameAs] ?? null);
        $id ??= $this->add($kind, $companyId, $claims, $text, $context, 'judged', $shownText, $evidenceNeeded);
        if ($sameAs !== null) {
            $this->itemIds[$sameAs] = $id;
        }
        $this->judgments[] = ['id' => $id, 'kind' => $kind, 'variant' => $this->variant, 'claims' => count($claims)];
    }

    /**
     * Na co čeká právě přehraný běh; platí do dalšího {@see self::begin()}.
     *
     * @return list<Judgment>
     */
    public function judgments(): array
    {
        return $this->judgments;
    }

    /**
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     */
    public function skipped(string $kind, string $companyId, array $claims, array $text, array $context, string $status): void
    {
        $this->add($kind, $companyId, $claims, $text, $context, $status);
        $this->incomplete = true;
    }

    /**
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     * @param  list<string>|null  $shownText
     */
    private function add(string $kind, string $companyId, array $claims, array $text, array $context, string $status, ?array $shownText = null, bool $evidenceNeeded = true): string
    {
        // Export je povinný: položka mimo běh by zmizela a běh by tiše neměl co čekat na soudce.
        if ($this->current === null) {
            throw new LogicException('Položka pro soudce mimo běh evalu.');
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
            'id' => $id = $prefix.':'.$ordinal,
            'case' => $run['case'], 'run' => $run['run'], 'kind' => $kind, 'variant' => $this->variant,
            'status' => $status, 'claims' => $claims, 'text' => $text, 'shown_text' => $shownText ?? $text,
            'context' => $context,
            'evidence' => $evidence, 'evidence_status' => $evidenceStatus, 'evidence_needed' => $evidenceNeeded,
        ];

        return $id;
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
            if (is_string($key) && self::isSecret($key)) {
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

    private static function isSecret(string $name): bool
    {
        return in_array(strtolower($name), ['authorization', 'headers', 'signature'], true)
            || (preg_match(self::SECRET_NAME, $name) === 1 && ! in_array($name, self::IDENTIFIERS, true));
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
        $this->itemIds = [];
        $this->judgments = [];
    }
}
