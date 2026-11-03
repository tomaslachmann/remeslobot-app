<?php

namespace App\Domain\Actions\Internal\EventConsumerBlocks;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\BlockedWriter;
use LogicException;

/** Každý zápis firemního stavu konzumenta prochází Actions::run a firemní RLS. */
final readonly class ActionBlockedWriter implements BlockedWriter
{
    public function __construct(private Actions $actions) {}

    public function block(string $company, string $consumer, string $fromTx, int $fromSeq, int $failedSeq, int $failures): void
    {
        $this->action($company, new BlockCompany($consumer, $fromTx, $fromSeq, $failedSeq, $failures));
    }

    public function advance(string $company, string $consumer, string $txId, int $seq, int $nextSeq): void
    {
        $this->action($company, new AdvanceCompany($consumer, $txId, $seq, $nextSeq));
    }

    public function release(string $company, string $consumer): void
    {
        $this->action($company, new ReleaseCompany($consumer));
    }

    public function retry(string $company, string $consumer, ?int $failedSeq = null): bool
    {
        return ($this->action($company, new RetryCompany($consumer, $failedSeq))['updated'] ?? false) === true;
    }

    /** @return array<string, mixed> */
    private function action(string $company, Action $action): array
    {
        $result = $this->actions->run(Actor::system($company), $action);
        if (! $result->ok()) {
            throw new LogicException('Technický stav konzumenta nelze změnit.');
        }

        return $result->data;
    }
}
