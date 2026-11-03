<?php

namespace App\Domain\Events\Internal;

use RuntimeException;
use Throwable;

/**
 * Konzument událost nezpracoval; opakování proběhne s odkladem.
 */
final class ConsumerFailed extends RuntimeException
{
    public static function at(string $consumer, Position $position, Throwable $e): self
    {
        return new self(sprintf('Konzument %s nezpracoval událost %d: %s.', $consumer, $position->seq, $e::class), previous: $e);
    }
}
