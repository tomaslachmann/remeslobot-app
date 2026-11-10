<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects\None;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemorySubject;

/** Paměť bez vazby: nepatří k člověku, zakázce ani řemeslníkovi, je společná firmě a žádné ID nemá. */
final readonly class NoSubject implements RememberSubject
{
    public function name(): string
    {
        return MemorySubject::None->value;
    }

    public function resolve(ToolCall $call, ToolRun $run): null
    {
        return null;
    }

    public function savedTo(Memory $memory): array
    {
        return ['about' => 'bez vazby'];
    }
}
