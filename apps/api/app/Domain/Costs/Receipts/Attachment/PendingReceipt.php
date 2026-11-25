<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Actions\Actor;
use App\Domain\Costs\Receipts\ReceiptReading;
use Illuminate\Support\Facades\Cache;

/**
 * Krátkodobý podklad pro další tah. Databázový store povoluje jen data bez tříd.
 *
 * @phpstan-import-type ReceiptSnapshot from ReceiptReading
 *
 * @phpstan-type ComparisonSnapshot array{expires: int, values: array{string, string, int, string, int, string}}
 */
final readonly class PendingReceipt
{
    private string $key;

    public function __construct(Actor $actor, string $fileId)
    {
        $this->key = "pending-receipt:{$actor->companyId}:{$actor->id}:{$fileId}";
    }

    public function rememberReading(ReceiptReading $reading): void
    {
        Cache::put($this->key.':reading', $reading->snapshot(), now()->addDay());
    }

    public function reading(): ?ReceiptReading
    {
        /** @var ReceiptSnapshot|null $fields */
        $fields = Cache::get($this->key.':reading');

        return $fields === null ? null : ReceiptReading::restore($fields);
    }

    public function rememberComparison(string $costId, ReceiptAttachment $comparison): void
    {
        $key = $this->key.':comparisons';
        Cache::lock($key.':lock', 10)->block(3, function () use ($key, $costId, $comparison): void {
            $expires = now()->addDay();
            $comparisons = $this->activeComparisons();
            $comparisons[$costId] = ['expires' => $expires->getTimestamp(), 'values' => $comparison->snapshot()];
            Cache::put($key, $comparisons, $expires);
        });
    }

    /** @return array<string, ReceiptAttachment> */
    public function comparisons(): array
    {
        return array_map(fn (array $snapshot) => new ReceiptAttachment(...$snapshot['values']), $this->activeComparisons());
    }

    /** @param list<string> $costIds */
    public function rememberCandidates(ReceiptRequest $request, array $costIds): void
    {
        Cache::put($this->key.':candidates', [$request->inputId, $request->turnId, $costIds], now()->addDay());
    }

    public function candidate(ReceiptRequest $request, int $number): ?string
    {
        /** @var array{string, string, list<string>}|null $list */
        $list = Cache::get($this->key.':candidates');
        if ($list === null || ! $request->follows($list[0], $list[1])) {
            return null;
        }

        return $list[2][$number - 1] ?? null;
    }

    public function pauseNew(ReceiptRequest $request): void
    {
        Cache::put($this->key.':new', [$request->inputId, $request->turnId], now()->addDay());
    }

    public function allowsNew(ReceiptRequest $request): bool
    {
        /** @var array{string, string}|null $paused */
        $paused = Cache::get($this->key.':new');

        return $paused === null || ($request->mode === ReceiptRequest::NEW && $request->follows(...$paused));
    }

    /** @return array<string, ComparisonSnapshot> */
    private function activeComparisons(): array
    {
        /** @var array<string, ComparisonSnapshot> $comparisons */
        $comparisons = Cache::get($this->key.':comparisons', []);
        $now = now()->getTimestamp();

        return array_filter($comparisons, fn (array $snapshot): bool => $snapshot['expires'] > $now);
    }
}
