<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Actions\Actor;
use App\Domain\Costs\Receipts\ReceiptReading;
use Illuminate\Support\Facades\Cache;

/**
 * Krátkodobý podklad pro další tah. Databázový store povoluje jen data bez tříd.
 *
 * @phpstan-import-type ReceiptSnapshot from ReceiptReading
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
        Cache::put($this->comparisonKey($costId), $comparison->snapshot(), now()->addDay());
    }

    public function comparison(string $costId): ?ReceiptAttachment
    {
        /** @var array{string, string, int, string, int, string}|null $values */
        $values = Cache::get($this->comparisonKey($costId));

        return $values === null ? null : new ReceiptAttachment(...$values);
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

    private function comparisonKey(string $costId): string
    {
        return $this->key.':comparison:'.$costId;
    }
}
