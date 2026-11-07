<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Support\Registry\NamedRegistry;

/** @extends NamedRegistry<JudgmentKind> */
final class JudgmentKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh exportovaného posouzení';
    }

    protected function type(): string
    {
        return JudgmentKind::class;
    }
}
