<?php

namespace App\Domain\Events\Internal\Blocked;

use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\Internal\ConsumerFailed;
use App\Domain\Events\Internal\Cursor;
use App\Domain\Events\Internal\Position;
use App\Support\Tenancy\CompanyContext;
use Throwable;

/** Odložené firmy dohání log po jedné události; účinek a kurzor se commitnou spolu. */
final readonly class BlockedReplay
{
    public function __construct(private EventLog $log) {}

    public function run(Consumer $consumer, int $limit): int
    {
        $processed = 0;
        foreach (BlockedCompanies::positions($consumer->name(), true, $limit) as $entry) {
            if (! is_string($entry->company_id ?? null)) {
                continue;
            }
            $frontier = Cursor::current($consumer->name());
            if ($frontier === null) {
                continue;
            }
            $next = null;
            $previous = null;
            $failures = null;
            $failedSeq = null;
            try {
                $processed += (int) CompanyContext::run($entry->company_id, function () use ($consumer, $entry, $frontier, &$next, &$previous, &$failures, &$failedSeq): bool {
                    if (! Cursor::claim($consumer->name(), $frontier)) {
                        return false;
                    }
                    $block = BlockedCompanies::find($consumer->name(), true);
                    if ($block === null) {
                        return false;
                    }
                    if (! is_numeric($block->failures ?? null) || ! is_numeric($block->failed_seq ?? null)) {
                        throw new \RuntimeException('Neplatný stav odložené firmy.');
                    }
                    $previous = BlockedCompanies::position($block);
                    $failures = (int) $block->failures;
                    $failedSeq = (int) $block->failed_seq;
                    Cursor::assertSameCluster($previous, $frontier);
                    $next = Cursor::companyPending($previous, $frontier);
                    if ($next === null) {
                        BlockedCompanies::release($entry->company_id, $consumer->name());

                        return true;
                    }
                    $consumer->handle($this->log->find($next->seq));
                    $following = Cursor::companyPending($next, $frontier);
                    if ($following === null) {
                        BlockedCompanies::release($entry->company_id, $consumer->name());
                    } else {
                        BlockedCompanies::advance($entry->company_id, $consumer->name(), $next, $following->seq);
                    }

                    return true;
                });
            } catch (Throwable $e) {
                if ($previous instanceof Position && $failures !== null && $failedSeq !== null) {
                    $this->failed($consumer, $entry->company_id, $previous, $failures, $failedSeq, $next, $e);
                } else {
                    report($e);
                }
            }
        }

        return $processed;
    }

    private function failed(Consumer $consumer, string $company, Position $previous, int $failures, int $failedSeq, ?Position $failed, Throwable $e): void
    {
        try {
            $result = CompanyContext::run($company, function () use ($consumer, $previous, $failures, $failedSeq, $failed): ?object {
                if (! Cursor::lock($consumer->name())) {
                    return null;
                }
                $block = BlockedCompanies::find($consumer->name());
                if ($block === null || ! is_numeric($block->failures ?? null) || BlockedCompanies::position($block) != $previous || (int) $block->failures !== $failures || $block->status !== 'retrying') {
                    return null;
                }

                return BlockedCompanies::fail($consumer->name(), $failed instanceof Position ? $failed->seq : $failedSeq, $failed === null);
            });
            if ($result === null) {
                return;
            }
            if ($result->first_error) {
                report($failed === null ? $e : ConsumerFailed::at($consumer->name(), $failed, $e));
            }
            if ($result->status === 'stopped') {
                report(new ConsumerBlocked($consumer->name(), $company, $failed instanceof Position ? $failed->seq : $failedSeq));
            }
        } catch (Throwable $notRecorded) {
            report($notRecorded);
            report($failed === null ? $e : ConsumerFailed::at($consumer->name(), $failed, $e));
        }
    }
}
