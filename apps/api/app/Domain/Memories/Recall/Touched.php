<?php

namespace App\Domain\Memories\Recall;

use App\Domain\Memories\MemorySubject;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Na koho nebo na co v rozhovoru přišla řeč (návrh vybavování v #285): subjekt paměti a jeho ID.
 * Paměť Šuplík nezná, proto jí adresu záznamu přeloží strana tahu.
 */
final readonly class Touched
{
    public string $id;

    public function __construct(public MemorySubject $subject, string $id)
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException("ID subjektu paměti {$id} není uuid.");
        }
        $this->id = strtolower($id);
    }
}
