<?php

namespace App\Domain\Files\Retention;

use App\Support\Registry\Named;

/** Modul odpovědného případu použití určuje, zda už lze záznam vymazat. */
interface RetentionClass extends Named
{
    public function mayDelete(string $fileId): bool;
}
