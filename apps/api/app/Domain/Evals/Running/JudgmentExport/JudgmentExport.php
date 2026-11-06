<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Domain\Ai\Calls\Secrets;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Running\BudgetExhausted;
use Closure;
use stdClass;
use Throwable;

/** Stav jednoho exportu, sdílený mezi spouštěčem a oběma soudci pouze po dobu příkazu. */
final class JudgmentExport
{
    public const int FORMAT_VERSION = 1;

    /** @var list<array{case: string, run: int, status: string}> */
    private array $runs = [];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    private int $next = 0;

    private ?int $current = null;

    private ?string $variant = null;

    public function __construct(private readonly JudgmentKinds $kinds) {}

    /** @param list<EvalCase> $cases */
    public function start(array $cases, int $repeat): void
    {
        for ($round = 1; $round <= $repeat; $round++) {
            foreach ($cases as $case) {
                $this->runs[] = ['case' => $case->id(), 'run' => $round, 'status' => 'not_started'];
            }
        }
    }

    public function begin(): void
    {
        if (isset($this->runs[$this->next])) {
            $this->current = $this->next++;
        }
    }

    public function finish(string $status): void
    {
        if ($this->current !== null) {
            $this->runs[$this->current]['status'] = $status;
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
     * @return T
     *
     * @param-immediately-invoked-callable $judge
     */
    public function capture(string $kind, string $companyId, array $claims, array $text, array $context, Closure $judge): mixed
    {
        if ($this->current === null) {
            return $judge();
        }

        $run = $this->runs[$this->current];
        $index = count($this->items);
        try {
            $item = $this->kinds->get($kind)->item($companyId, $claims, $text, $context);
        } catch (Throwable) {
            // Export je diagnostika, chyba čtení důkazů nesmí změnit verdikt ani útratu.
            $item = ['claims' => $claims, 'text' => $text, 'evidence' => null, 'evidence_status' => 'unavailable'];
        }
        $this->items[] = [
            'case' => $run['case'], 'run' => $run['run'], 'kind' => $kind, 'variant' => $this->variant,
            'status' => 'judged',
            ...$item,
        ];

        try {
            return $judge();
        } catch (Throwable $e) {
            $this->items[$index]['status'] = BudgetExhausted::in($e) === null ? 'failed' : 'budget_exhausted';

            throw $e;
        }
    }

    /** @return array{format_version: int, runs: list<array{case: string, run: int, status: string}>, items: list<array<array-key, mixed>>} */
    public function document(): array
    {
        return [
            'format_version' => self::FORMAT_VERSION,
            'runs' => $this->runs,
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
            if (is_string($key) && in_array(strtolower($key), ['authorization', 'headers', 'api_key', 'access_token', 'refresh_token', 'token', 'secret', 'password'], true)) {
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
        $this->next = 0;
        $this->current = null;
        $this->variant = null;
    }
}
