<?php

namespace App\Domain\Files\Subjects;

use App\Support\Registry\Named;

/** Typ vlastníka souboru ověřuje existenci subjektu v aktivní firmě. */
interface FileSubject extends Named
{
    public function exists(string $id): bool;

    /** Vazba pro časovou osu zakázky, je-li pro tento subjekt známá. */
    public function jobId(string $id): ?string;
}
