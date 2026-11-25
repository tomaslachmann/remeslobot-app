<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Actions\Actor;
use App\Domain\Costs\Receipts\ReceiptReading;
use App\Domain\Costs\Receipts\Receipts;
use Illuminate\Support\Facades\Cache;

/**
 * Krátkodobý podklad pro další tah. Databázový store povoluje jen data bez tříd.
 *
 * @phpstan-import-type ReceiptSnapshot from ReceiptReading
 * @phpstan-import-type ReceiptCandidate from Receipts
 *
 * @phpstan-type Offer array{input_id: string, turn_id: string, job_id: ?string, candidates: list<ReceiptCandidate>}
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

    /** @param list<ReceiptCandidate> $candidates */
    public function rememberCandidates(ReceiptRequest $request, ?string $jobId, array $candidates): void
    {
        Cache::put($this->key.':candidates', [
            'input_id' => $request->inputId, 'turn_id' => $request->turnId, 'job_id' => $jobId, 'candidates' => $candidates,
        ], now()->addDay());
    }

    /** @return list<ReceiptCandidate>|null */
    public function listedCandidates(?string $jobId): ?array
    {
        $offer = $this->offer();

        return $offer !== null && ($jobId === null || $jobId === $offer['job_id']) ? $offer['candidates'] : null;
    }

    public function candidate(ReceiptRequest $request, int $number): ?string
    {
        $offer = $this->offer();
        if ($offer === null || ! $request->follows($offer['input_id'], $offer['turn_id'])) {
            return null;
        }

        return $offer['candidates'][$number - 1]['cost_id'] ?? null;
    }

    /** @return Offer|null */
    private function offer(): ?array
    {
        /** @var Offer|null $offer */
        $offer = Cache::get($this->key.':candidates');

        return $offer;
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
}
