<?php

namespace App\Domain\Events\Internal;

/**
 * Místo v logu v pořadí čtení konzumentů: transakce zápisu (`xid8`) a pořadí `seq`.
 */
final readonly class Position
{
    public function __construct(
        public string $txId,
        public int $seq,
        public ?string $companyId = null,
    ) {}

    public static function start(): self
    {
        return new self('0', 0);
    }
}
