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
            try {
                $processed += (int) CompanyContext::run($entry->company_id, function () use ($consumer, $entry, $frontier, &$next, &$previous): bool {
                    if (! Cursor::claim($consumer->name(), $frontier)) {
                        return false;
                    }
                    $block = BlockedCompanies::find($consumer->name());
                    if ($block === null || ! is_string($block->retry_at) || now()->parse($block->retry_at)->isFuture()) {
                        return false;
                    }
                    $previous = BlockedCompanies::position($block);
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
                if ($next instanceof Position && $previous instanceof Position) {
                    $this->failed($consumer, $entry->company_id, $frontier, $previous, $next, $e);
                } else {
                    report($e);
                }
            }
        }

        return $processed;
    }

    private function failed(Consumer $consumer, string $company, Position $frontier, Position $previous, Position $failed, Throwable $e): void
    {
        try {
            $newFailure = CompanyContext::run($company, function () use ($consumer, $company, $frontier, $previous, $failed): bool {
                if (! Cursor::claim($consumer->name(), $frontier)) {
                    return false;
                }
                $block = BlockedCompanies::find($consumer->name());
                if ($block === null || BlockedCompanies::position($block) != $previous) {
                    return false;
                }
                $new = is_numeric($block->failed_seq ?? null) && ((int) $block->failed_seq !== $failed->seq || (is_numeric($block->failures ?? null) && (int) $block->failures === 0));
                BlockedCompanies::retry($company, $consumer->name(), $failed->seq);

                return $new;
            });
            if ($newFailure) {
                report(ConsumerFailed::at($consumer->name(), $failed, $e));
            }
        } catch (Throwable $notRecorded) {
            report($notRecorded);
            report(ConsumerFailed::at($consumer->name(), $failed, $e));
        }
    }
}
