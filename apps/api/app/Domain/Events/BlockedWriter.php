<?php

namespace App\Domain\Events;

/** Firemní zápis technického kurzoru bez závislosti jádra na provádění akcí. */
interface BlockedWriter
{
    public function block(string $company, string $consumer, string $fromTx, int $fromSeq, int $failedSeq, int $failures): void;

    public function advance(string $company, string $consumer, string $txId, int $seq, int $nextSeq): void;

    public function release(string $company, string $consumer): void;

    public function retry(string $company, string $consumer, ?int $failedSeq = null): bool;
}
