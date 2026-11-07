<?php

namespace App\Domain\Assistant\Script;

/** Téma nebo šablona scénáře: stabilní `id` a obsah, na který odkazují tvrzení odpovědi. */
final readonly class ScriptEntry
{
    /** @param  array<string, mixed>  $content */
    public function __construct(public string $id, public array $content) {}

    /** @return array<string, mixed> */
    public function data(): array
    {
        return ['id' => $this->id, ...$this->content];
    }
}
