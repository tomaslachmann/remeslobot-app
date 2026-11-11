<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Drawer\Records\Jobs\Sentences\JobSentences;
use App\Http\OpenApi\Names\RegistryNames;

/** Jméno věty stavu zakázky z registru {@see JobSentences} (řádek a detail zakázky v šuplíku, #949). */
final class JobSentenceName implements RegistryNames
{
    public static function names(): array
    {
        return app(JobSentences::class)->names();
    }
}
