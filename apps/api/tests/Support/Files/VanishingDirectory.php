<?php

namespace Tests\Support\Files;

/**
 * Falešný disk (stream wrapper): kořen obsahuje jediný adresář, který mezi výpisem a otevřením někdo smazal.
 * Závod dvou procesů se skutečným diskem by v testu nešel vyvolat spolehlivě.
 */
final class VanishingDirectory
{
    /** @var resource|null */
    public $context;

    /** @var list<string> adresáře, které se někdo pokusil otevřít */
    public static array $opened = [];

    /** @var list<string> */
    private array $entries = [];

    public function dir_opendir(string $path, int $options): bool
    {
        self::$opened[] = $path;
        $this->entries = ['export.build'];

        return ! str_ends_with($path, '.build');
    }

    public function dir_readdir(): string|false
    {
        return array_shift($this->entries) ?? false;
    }

    public function dir_rewinddir(): bool
    {
        $this->entries = ['export.build'];

        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0040700, 'size' => 0, 'mtime' => 0];
    }
}
