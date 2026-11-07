<?php

namespace App\Domain\Assistant\Script;

/** Téma nebo šablona scénáře: stabilní `id` a obsah, na který odkazují tvrzení odpovědi. */
final readonly class ScriptEntry
{
    /** Klíč obsahu s kalendářním dnem: téma s ním říká termín. */
    public const string DATE = 'date';

    /** @param  array<string, mixed>  $content */
    public function __construct(public string $id, public array $content) {}

    public function hasDate(): bool
    {
        return array_key_exists(self::DATE, $this->content);
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return ['id' => $this->id, ...$this->content];
    }
}
