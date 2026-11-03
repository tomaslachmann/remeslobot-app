<?php

namespace App\Domain\Events\Internal\Blocked;

use RuntimeException;

/** Jediné hlášení při odstavení firmy; další opakování nevytváří záplavu. */
final class ConsumerBlocked extends RuntimeException
{
    public function __construct(string $consumer, string $company, int $seq)
    {
        parent::__construct("Konzument {$consumer} je pro firmu {$company} pozastaven na události {$seq}.");
    }
}
